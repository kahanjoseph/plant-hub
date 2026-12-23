import argparse
import http.client
import json
import logging
import os
import subprocess
import tempfile
import threading
import time
from collections import deque
from dataclasses import dataclass, field
from datetime import datetime, timezone
from pathlib import Path
from urllib.error import HTTPError, URLError
from urllib.request import Request, urlopen
from uuid import uuid4

try:
    from app.Deer.training_frames import TrainingFrames
except ImportError:  # Run as a script by systemd, with app/Deer on sys.path.
    from training_frames import TrainingFrames

WIDTH, HEIGHT, FPS = 960, 540, 2
END_GRACE = 60
CONFIRMATION_WINDOW = 4
STANDARD_CONFIDENCE = 0.75
STRONG_CONFIDENCE = 0.85
SINGLE_FRAME_CONFIDENCE = 0.90
SUPPORTING_CONFIDENCE = 0.65
PERSON_CONFIDENCE = 0.65
PERSON_HOLD_SECONDS = 6
PERSON_REPORT_INTERVAL = 30
DELIVERY_TIMEOUT = 1.5
DELIVERY_RETRY = 5
REJECTED_STATUSES = {400, 409, 422}
VAAPI_DEVICE = "/dev/dri/renderD128"
MODEL = "kaggle:google/speciesnet/pyTorch/v4.0.3b/1"
logger = logging.getLogger(__name__)


class StreamError(RuntimeError):
    """The FFmpeg decoder stopped producing frames."""


def species_guesses(prediction):
    """Return SpeciesNet's (label, score) guesses for the frame, best first."""
    detection = next(iter(prediction.get("detections", [])), {})
    classification = detection.get("raw_classifications", {})
    scores = map(float, classification.get("scores", []))
    return list(zip(classification.get("classes", []), scores))


def deer_confidence(prediction):
    """Return the deer score of SpeciesNet's top class, or None when it gave no classification."""
    guesses = species_guesses(prediction)
    if not guesses:
        return None

    label, score = guesses[0]
    taxonomy = label.casefold().split(";")
    return score if len(taxonomy) >= 5 and taxonomy[4] == "odocoileus" else 0.0


@dataclass
class CandidateFrame:
    observed: float
    confidence: float
    guesses: list[tuple[str, float]]
    pixels: bytes | None = field(default=None, repr=False)

    def is_person(self):
        if not self.guesses:
            return False
        label, score = self.guesses[0]
        return score >= PERSON_CONFIDENCE and label.casefold().rsplit(";", 1)[-1] == "human"

    def log_data(self):
        return {
            "observed_at": datetime.fromtimestamp(self.observed, timezone.utc).isoformat(),
            "deer_confidence": self.confidence,
            "classifications": [{"label": label, "score": score} for label, score in self.guesses],
        }


class Sightings:
    def __init__(self, path=None, *, camera=None):
        self.path = path
        self.camera = camera
        self.lock = threading.RLock()
        self.changed = threading.Event()
        self.state = self.load()
        self.candidate = None
        self.person_candidate = None
        self.person_frames = None
        self.person_reported = None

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

    def event(self, kind, observed, confidence=None, trigger_rule=None, frames=()):
        payload = {
            "event_id": self.state["active"]["id"],
            "type": kind,
            "observed_at": datetime.fromtimestamp(observed, timezone.utc).isoformat(),
        }
        if confidence is not None:
            payload["confidence"] = confidence
        if trigger_rule is not None:
            payload["trigger_rule"] = trigger_rule
        if frames:
            payload["frames"] = [frame.log_data() for frame in frames]
        self.state["pending"].append(payload)
        self.changed.set()

    def report_person(self, observed):
        """Tell the app a person is in view, at most once per interval, so it can keep the fence off."""
        if self.person_reported is not None and 0 <= observed - self.person_reported < PERSON_REPORT_INTERVAL:
            return
        self.person_reported = observed
        self.state["pending"].append({
            "event_id": str(uuid4()),
            "type": "person",
            "observed_at": datetime.fromtimestamp(observed, timezone.utc).isoformat(),
        })
        self.save()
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
            self.person_candidate = None
            self.person_frames = None
            active = self.state["active"]
            if active and now - active["seen"] >= END_GRACE:
                self.finish()

    def observe(self, observed, confidence, prediction=None, pixels=None):
        """Feed one classified frame. Returns (event_id, frames) when it confirms a new sighting, otherwise None."""
        if confidence is None:
            return

        with self.lock:
            guesses = species_guesses(prediction)[:3] if prediction is not None else []
            current = CandidateFrame(observed, confidence, guesses, pixels)
            if current.is_person():
                previous_person = self.person_candidate
                if previous_person is not None and 0 <= observed - previous_person.observed <= CONFIRMATION_WINDOW:
                    self.person_frames = (previous_person, current)
                    self.report_person(observed)
                self.person_candidate = current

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
            self.candidate = current
            paired = previous is not None and 0 <= observed - previous.observed <= CONFIRMATION_WINDOW
            if paired and min(previous.confidence, confidence) >= STANDARD_CONFIDENCE:
                frames, trigger_rule = (previous, current), "two_at_75"
            elif paired and max(previous.confidence, confidence) >= STRONG_CONFIDENCE:
                frames, trigger_rule = (previous, current), "one_at_85_one_at_65"
            elif confidence >= SINGLE_FRAME_CONFIDENCE:
                frames, trigger_rule = (current,), "one_at_90"
            else:
                return

            if self.person_frames is not None and 0 <= observed - self.person_frames[-1].observed <= PERSON_HOLD_SECONDS:
                self.candidate = None
                self.log_confirmation(frames, trigger_rule, "deer_sighting_blocked_person", person_frames=self.person_frames)
                return

            self.candidate = None
            event_id = str(uuid4())
            self.state["active"] = {"id": event_id, "seen": observed}
            self.event("start", frames[0].observed, max(frame.confidence for frame in frames), trigger_rule, frames)
            self.save()
            self.log_confirmation(frames, trigger_rule, "deer_sighting_triggered", event_id)
            return event_id, frames

    def log_confirmation(self, frames, trigger_rule, event, event_id=None, *, person_frames=None):
        record = {
            "event": event,
            "camera": self.camera,
            "model": MODEL,
            "trigger_rule": trigger_rule,
            "frames": [frame.log_data() for frame in frames],
        }
        if event_id is not None:
            record["event_id"] = event_id
        if person_frames is not None:
            record["person_frames"] = [frame.log_data() for frame in person_frames]
        logger.info(json.dumps(record))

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


def gpu_decoder(ffmpeg, device=VAAPI_DEVICE):
    """Return the VA-API device when FFmpeg can open it, so the GPU decodes and the CPU is left to the model."""
    probe = [
        ffmpeg, "-nostdin", "-loglevel", "error", "-init_hw_device", f"vaapi=gpu:{device}",
        "-f", "lavfi", "-i", "nullsrc=s=64x64", "-frames:v", "1", "-f", "null", "-",
    ]
    try:
        subprocess.run(probe, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=20, check=True)
    except (OSError, subprocess.SubprocessError):
        return None
    return device


def decoder_command(source, replay, ffmpeg, gpu_device=None):
    input_options = ["-re"] if replay else [
        "-rtsp_transport", "tcp", "-timeout", "5000000",
        "-analyzeduration", "0", "-probesize", "32768",
    ]
    if gpu_device:
        input_options += ["-hwaccel", "vaapi", "-hwaccel_device", gpu_device]
    filters = (
        f"fps={FPS},scale={WIDTH}:{HEIGHT}:force_original_aspect_ratio=decrease,"
        f"pad={WIDTH}:{HEIGHT}:(ow-iw)/2:(oh-ih)/2"
    )
    return [
        ffmpeg, "-nostdin", "-loglevel", "error", "-threads", "2",
        *input_options, "-i", source, "-an", "-vf", filters,
        "-c:v", "rawvideo", "-threads:v", "1", "-pix_fmt", "rgb24", "-f", "rawvideo", "-",
    ]


def frames(source, replay, ffmpeg, gpu_device=None):
    with subprocess.Popen(decoder_command(source, replay, ffmpeg, gpu_device), stdout=subprocess.PIPE) as decoder:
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


def classify(model, pixels, image_file):
    """Return SpeciesNet's prediction for the frame, empty when it could not classify it."""
    from PIL import Image

    Image.frombytes("RGB", (WIDTH, HEIGHT), pixels).save(image_file)
    result = model.classify(
        instances_dict={"instances": [{"filepath": str(image_file)}]},
        run_mode="multi_thread", batch_size=1, progress_bars=False,
    )
    prediction = result["predictions"][0]
    if "CLASSIFIER" in prediction.get("failures", []):
        return {}
    return prediction


def observe_frame(sightings, model, observed, pixels, image_file, frames_root=None):
    prediction = classify(model, pixels, image_file)
    confirmed = sightings.observe(observed, deer_confidence(prediction), prediction, pixels)
    if confirmed and frames_root:
        save_sighting_frames(frames_root, *confirmed)
    return prediction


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


def save_sighting_frames(root, event_id, frames, write_image=save_jpeg):
    """Save the frames that triggered a sighting as <root>/<event_id>/<position>.jpg, in the order the event lists them.

    Must never stop detection, so storage errors are logged and skipped.
    """
    folder = Path(root) / event_id
    try:
        folder.mkdir(parents=True, exist_ok=True)
        for position, frame in enumerate(frames, start=1):
            write_image(frame.pixels, folder / f"{position}.jpg")
    except OSError as error:
        print(f"Sighting frames not saved: {type(error).__name__}: {error}", flush=True)


def training_frames_root(state_file):
    return Path(os.environ.get("DEER_TRAINING_FRAMES_PATH", state_file.parent / "training-frames"))


def sighting_frames_root(state_file):
    """Beside the training photos by default, which is where config/deer.php looks too."""
    return Path(os.environ.get("DEER_SIGHTING_FRAMES_PATH", training_frames_root(state_file).with_name("sighting-frames")))


def training_frames(state_file, camera):
    """Keep animal and empty-scene photos next to the detector state unless DEER_TRAINING_FRAMES=off."""
    if os.environ.get("DEER_TRAINING_FRAMES", "on").casefold() == "off":
        return None
    budget = float(os.environ.get("DEER_TRAINING_FRAMES_BUDGET_GB", "5")) * 1024 ** 3
    return TrainingFrames(training_frames_root(state_file), camera, budget, save_jpeg)


def keep_training_frame(keeper, observed, pixels, prediction):
    """Training frames must never stop detection, so storage errors are logged and skipped."""
    try:
        keeper.observe(observed, pixels, species_guesses(prediction))
    except OSError as error:
        print(f"Training frame not saved: {type(error).__name__}: {error}", flush=True)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--ffmpeg", default="ffmpeg")
    args = parser.parse_args()

    logging.basicConfig(format="%(message)s")
    logger.setLevel(logging.INFO)
    model = load_model()
    with tempfile.TemporaryDirectory(prefix="deer-frame-") as directory:
        image_file = Path(directory) / "frame.jpg"
        state_file = Path(os.environ["DEER_STATE_PATH"])
        source = os.environ["DEER_DETECT_STREAM"]
        endpoint = os.environ["DEER_INGEST_URL"]
        token = os.environ["DEER_INGEST_TOKEN"]
        camera = os.environ.get("DEER_CAMERA_KEY", "camera-01")
        gpu_device = gpu_decoder(args.ffmpeg)
        print(f"Decoding {source} on the {'GPU (VA-API)' if gpu_device else 'CPU'}.", flush=True)
        sightings = Sightings(state_file, camera=camera)
        keeper = training_frames(state_file, camera)
        frames_root = sighting_frames_root(state_file)
        threading.Thread(
            target=sightings.deliver_forever, args=(endpoint, token, camera), daemon=True,
        ).start()
        while True:
            try:
                for _, observed, pixels in frames(source, False, args.ffmpeg, gpu_device):
                    prediction = observe_frame(sightings, model, observed, pixels, image_file, frames_root)
                    if keeper:
                        keep_training_frame(keeper, observed, pixels, prediction)
            except (StreamError, OSError) as error:
                print(f"Detector interrupted ({type(error).__name__}); reconnecting to the local stream.", flush=True)
            sightings.interrupt(time.time())
            time.sleep(2)


if __name__ == "__main__":
    raise SystemExit(main())
