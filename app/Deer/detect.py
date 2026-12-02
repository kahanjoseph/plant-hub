import argparse
import http.client
import json
import os
import subprocess
import tempfile
import threading
import time
from collections import deque
from datetime import datetime, timezone
from pathlib import Path
from urllib.error import HTTPError, URLError
from urllib.request import Request, urlopen
from uuid import uuid4

try:
    from app.Deer.training_frames import TrainingFrames, grid_sample
except ImportError:  # Run as a script by systemd, with app/Deer on sys.path.
    from training_frames import TrainingFrames, grid_sample

WIDTH, HEIGHT, FPS = 960, 540, 2
END_GRACE = 60
CONFIRMATION_WINDOW = 2
STANDARD_CONFIDENCE = 0.75
STRONG_CONFIDENCE = 0.85
SUPPORTING_CONFIDENCE = 0.65
DELIVERY_TIMEOUT = 1.5
DELIVERY_RETRY = 5
REJECTED_STATUSES = {400, 409, 422}
MODEL = "kaggle:google/speciesnet/pyTorch/v4.0.3b/1"


class StreamError(RuntimeError):
    """The FFmpeg decoder stopped producing frames."""


def deer_confidence(prediction):
    """Return the deer score of SpeciesNet's top class, or None when it gave no classification."""
    detection = next(iter(prediction.get("detections", [])), {})
    classification = detection.get("raw_classifications", {})
    labels = classification.get("classes", [])
    scores = classification.get("scores", [])
    if not labels or not scores:
        return None

    taxonomy = labels[0].casefold().split(";")
    return float(scores[0]) if len(taxonomy) >= 5 and taxonomy[4] == "odocoileus" else 0.0


class Sightings:
    def __init__(self, path=None):
        self.path = path
        self.lock = threading.RLock()
        self.changed = threading.Event()
        self.state = self.load()
        self.candidate = None

    def load(self):
        empty = {"active": None, "pending": []}
        if not self.path or not self.path.exists():
            return empty
        try:
            return json.loads(self.path.read_text())
        except (json.JSONDecodeError, UnicodeDecodeError):
            self.path.replace(self.path.with_suffix(".corrupt"))
            print(f"Detector state was unreadable; moved it to {self.path.with_suffix('.corrupt')}.", flush=True)
            return empty

    def save(self):
        if self.path:
            with self.lock:
                temporary = self.path.with_suffix(".tmp")
                temporary.write_text(json.dumps(self.state))
                temporary.replace(self.path)

    def event(self, kind, observed, confidence=None, trigger_rule=None):
        payload = {
            "event_id": self.state["active"]["id"],
            "type": kind,
            "observed_at": datetime.fromtimestamp(observed, timezone.utc).isoformat(),
        }
        if confidence is not None:
            payload["confidence"] = confidence
        if trigger_rule is not None:
            payload["trigger_rule"] = trigger_rule
        self.state["pending"].append(payload)
        self.changed.set()

    def finish(self):
        with self.lock:
            self.candidate = None
            active = self.state["active"]
            if active:
                self.event("end", active["seen"])
                self.state["active"] = None
                self.save()

    def interrupt(self, now):
        """Forget the unconfirmed frame after a stream gap, keeping an active visit open within the grace period."""
        with self.lock:
            self.candidate = None
            active = self.state["active"]
            if active and now - active["seen"] >= END_GRACE:
                self.finish()

    def observe(self, observed, confidence):
        if confidence is None:
            return

        with self.lock:
            active = self.state["active"]
            if active and observed - active["seen"] >= END_GRACE:
                self.finish()
                active = None

            if active:
                if confidence >= STANDARD_CONFIDENCE:
                    active["seen"] = observed
                    self.save()
                return

            previous = self.candidate
            self.candidate = None
            if confidence < SUPPORTING_CONFIDENCE:
                return

            if previous is not None:
                previous_at, previous_confidence = previous
                trigger_rule = None
                if 0 <= observed - previous_at <= CONFIRMATION_WINDOW:
                    if min(previous_confidence, confidence) >= STANDARD_CONFIDENCE:
                        trigger_rule = "two_at_75"
                    elif max(previous_confidence, confidence) >= STRONG_CONFIDENCE:
                        trigger_rule = "one_at_85_one_at_65"

                if trigger_rule is not None:
                    self.state["active"] = {"id": str(uuid4()), "seen": observed}
                    self.event("start", previous_at, max(previous_confidence, confidence), trigger_rule)
                    self.save()
                    return

            self.candidate = (observed, confidence)

    def deliver(self, endpoint, token, camera):
        """Send pending events in order. Returns False when delivery should be retried later."""
        while True:
            with self.lock:
                if not self.state["pending"]:
                    return True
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
                with urlopen(request, timeout=DELIVERY_TIMEOUT) as response:
                    status = response.status
            except HTTPError as error:
                status = error.code
            except (OSError, http.client.HTTPException) as error:
                print(f"Detector event queued for retry: {type(error).__name__}", flush=True)
                return False

            if status in REJECTED_STATUSES:
                print(f"Detector event {event['type']} {event['event_id']} rejected with {status}; dropping it.", flush=True)
            elif not 200 <= status < 300:
                print(f"Detector event queued for retry: HTTP {status}", flush=True)
                return False

            with self.lock:
                self.state["pending"].pop(0)
                self.save()

    def deliver_forever(self, endpoint, token, camera):
        while True:
            self.changed.clear()
            if not self.deliver(endpoint, token, camera):
                time.sleep(DELIVERY_RETRY)
                continue
            self.changed.wait(DELIVERY_RETRY)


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
                raise StreamError("FFmpeg stopped decoding the source.")
        finally:
            if decoder.poll() is None:
                decoder.terminate()
            thread.join(timeout=6)


def identify(model, pixels, image_file):
    """Return the frame's deer confidence, or None when SpeciesNet could not classify it."""
    from PIL import Image

    Image.frombytes("RGB", (WIDTH, HEIGHT), pixels).save(image_file)
    result = model.classify(
        instances_dict={"instances": [{"filepath": str(image_file)}]},
        run_mode="multi_thread", batch_size=1, progress_bars=False,
    )
    prediction = result["predictions"][0]
    if "CLASSIFIER" in prediction.get("failures", []):
        return None
    return deer_confidence(prediction)


def load_model():
    import torch
    from speciesnet import SpeciesNet

    torch.set_num_threads(2)
    torch.set_num_interop_threads(1)
    return SpeciesNet(MODEL, components="classifier", multiprocessing=False)


def save_jpeg(pixels, path):
    from PIL import Image

    temporary = path.with_suffix(".part")
    Image.frombytes("RGB", (WIDTH, HEIGHT), pixels).save(temporary, format="JPEG", quality=90)
    temporary.replace(path)


def training_frames(state_file, camera):
    """Keep motion-event frames next to the detector state unless DEER_TRAINING_FRAMES=off."""
    if os.environ.get("DEER_TRAINING_FRAMES", "on").casefold() == "off":
        return None
    root = Path(os.environ.get("DEER_TRAINING_FRAMES_PATH", state_file.parent / "training-frames"))
    budget = float(os.environ.get("DEER_TRAINING_FRAMES_BUDGET_GB", "5")) * 1024 ** 3
    return TrainingFrames(root, camera, budget, save_jpeg)


def keep_training_frame(keeper, observed, pixels, confidence):
    """Training frames must never stop detection, so storage errors are logged and skipped."""
    try:
        keeper.observe(observed, pixels, grid_sample(pixels, WIDTH, HEIGHT), confidence)
    except OSError as error:
        print(f"Training frame not saved: {type(error).__name__}: {error}", flush=True)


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
        keeper = training_frames(state_file, camera)
        threading.Thread(
            target=sightings.deliver_forever, args=(endpoint, token, camera), daemon=True,
        ).start()
        while True:
            try:
                for _, observed, pixels in frames(source, False, args.ffmpeg):
                    confidence = identify(model, pixels, image_file)
                    sightings.observe(observed, confidence)
                    if keeper:
                        keep_training_frame(keeper, observed, pixels, confidence)
            except (StreamError, OSError) as error:
                print(f"Detector interrupted ({type(error).__name__}); reconnecting to the local stream.", flush=True)
            sightings.interrupt(time.time())
            time.sleep(2)


if __name__ == "__main__":
    raise SystemExit(main())
