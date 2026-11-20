import argparse
import json
import os
import subprocess
import tempfile
import threading
import time
from collections import deque
from datetime import datetime, timezone
from pathlib import Path
from urllib.error import URLError
from urllib.request import Request, urlopen
from uuid import uuid4

WIDTH, HEIGHT, FPS = 960, 540, 2
END_GRACE = 4
MODEL = "kaggle:google/speciesnet/pyTorch/v4.0.3b/1"


def deer_confidence(prediction):
    detection = next(iter(prediction.get("detections", [])), {})
    classification = detection.get("raw_classifications", {})
    labels = classification.get("classes", [])
    scores = classification.get("scores", [])
    if not labels or not scores:
        raise RuntimeError("SpeciesNet returned no classification for the frame.")

    taxonomy = labels[0].casefold().split(";")
    return float(scores[0]) if len(taxonomy) >= 5 and taxonomy[4] == "odocoileus" else 0.0


class Sightings:
    def __init__(self, path=None):
        self.path = path
        self.state = (
            json.loads(path.read_text()) if path and path.exists()
            else {"active": None, "pending": []}
        )
        self.candidate = None

    def save(self):
        if self.path:
            temporary = self.path.with_suffix(".tmp")
            temporary.write_text(json.dumps(self.state))
            temporary.replace(self.path)

    def event(self, kind, observed, confidence=None):
        payload = {
            "event_id": self.state["active"]["id"],
            "type": kind,
            "observed_at": datetime.fromtimestamp(observed, timezone.utc).isoformat(),
        }
        if confidence is not None:
            payload["confidence"] = confidence
        self.state["pending"].append(payload)

    def finish(self):
        active = self.state["active"]
        if active:
            self.event("end", active["seen"])
            self.state["active"] = None
            self.candidate = None
            self.save()

    def observe(self, observed, confidence):
        active = self.state["active"]
        if confidence >= 0.75:
            if active:
                active["seen"] = observed
                self.save()
            elif self.candidate is not None and observed - self.candidate <= 2:
                self.state["active"] = {"id": str(uuid4()), "seen": observed}
                self.event("start", self.candidate, confidence)
                self.candidate = None
                self.save()
            else:
                self.candidate = observed
        else:
            self.candidate = None
            if active and observed - active["seen"] >= END_GRACE:
                self.finish()

    def deliver(self, endpoint, token, camera):
        while self.state["pending"]:
            event = self.state["pending"][0]
            request = Request(
                endpoint,
                data=json.dumps({"camera": camera, **event}).encode(),
                headers={
                    "Content-Type": "application/json",
                    "Accept": "application/json",
                    "Authorization": f"Bearer {token}",
                },
            )
            try:
                with urlopen(request, timeout=1.5) as response:
                    if response.status != 204:
                        print(f"Unexpected detector event response: {response.status}", flush=True)
                        return
            except (URLError, TimeoutError) as error:
                print(f"Detector event queued for retry: {type(error).__name__}", flush=True)
                return
            self.state["pending"].pop(0)
            self.save()


def frames(source, replay, ffmpeg):
    input_options = ["-re"] if replay else [
        "-rtsp_transport", "tcp", "-timeout", "5000000",
        "-analyzeduration", "0", "-probesize", "32768",
    ]
    filters = (
        f"fps={FPS},scale={WIDTH}:{HEIGHT}:force_original_aspect_ratio=decrease,"
        f"pad={WIDTH}:{HEIGHT}:(ow-iw)/2:(oh-ih)/2"
    )
    command = [
        ffmpeg, "-nostdin", "-loglevel", "error", "-threads", "2",
        *input_options, "-i", source, "-an", "-vf", filters,
        "-c:v", "rawvideo", "-threads:v", "1", "-pix_fmt", "rgb24", "-f", "rawvideo", "-",
    ]
    with subprocess.Popen(command, stdout=subprocess.PIPE) as decoder:
        size = WIDTH * HEIGHT * 3
        latest = deque(maxlen=1)
        finished = threading.Event()

        def consume():
            try:
                number = 0
                while len(image := decoder.stdout.read(size)) == size:
                    latest.append((number, time.time(), image))
                    number += 1
            finally:
                finished.set()

        thread = threading.Thread(target=consume, daemon=True)
        thread.start()
        try:
            while not finished.is_set() or latest:
                if latest:
                    yield latest.pop()
                else:
                    time.sleep(0.035)
            if decoder.wait() != 0:
                raise RuntimeError("FFmpeg stopped decoding the source.")
        finally:
            if decoder.poll() is None:
                decoder.terminate()
            thread.join(timeout=6)


def identify(model, pixels, image_file):
    from PIL import Image

    Image.frombytes("RGB", (WIDTH, HEIGHT), pixels).save(image_file)
    result = model.classify(
        instances_dict={"instances": [{"filepath": str(image_file)}]},
        run_mode="multi_thread", batch_size=1, progress_bars=False,
    )
    prediction = result["predictions"][0]
    if "CLASSIFIER" in prediction.get("failures", []):
        raise RuntimeError("SpeciesNet could not classify the frame.")
    return deer_confidence(prediction)


def load_model():
    import torch
    from speciesnet import SpeciesNet

    torch.set_num_threads(2)
    torch.set_num_interop_threads(1)
    return SpeciesNet(MODEL, components="classifier", multiprocessing=False)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--ffmpeg", default="ffmpeg")
    args = parser.parse_args()

    model = load_model()
    with tempfile.TemporaryDirectory(prefix="deer-frame-") as directory:
        image_file = Path(directory) / "frame.jpg"
        state_file = Path(os.environ["DEER_STATE_PATH"])
        sightings = Sightings(state_file)
        source = os.environ["DEER_DETECT_STREAM"]
        endpoint = os.environ["DEER_INGEST_URL"]
        token = os.environ["DEER_INGEST_TOKEN"]
        camera = os.environ.get("DEER_CAMERA_KEY", "camera-01")
        while True:
            try:
                sightings.deliver(endpoint, token, camera)
                for _, observed, pixels in frames(source, False, args.ffmpeg):
                    sightings.observe(observed, identify(model, pixels, image_file))
                    sightings.deliver(endpoint, token, camera)
            except RuntimeError:
                print("Detector interrupted; reconnecting to the local stream.", flush=True)
            sightings.finish()
            sightings.deliver(endpoint, token, camera)
            time.sleep(2)


if __name__ == "__main__":
    raise SystemExit(main())
