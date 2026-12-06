import argparse
import json
import math
import sys
import tempfile
import time
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[3]))
from app.Deer.detect import FPS, Sightings, frames, load_model, observe_frame


def check_clip(clip, expected, first_visible, model, image_file, ffmpeg):
    sightings = Sightings()
    first_visible_at = None
    first_event_at = None
    decoded = 0
    for number, observed, pixels in frames(str(clip), True, ffmpeg):
        decoded += 1
        if first_visible_at is None and first_visible is not None and number / FPS >= first_visible:
            first_visible_at = observed - (number / FPS - first_visible)
        observe_frame(sightings, model, observed, pixels, image_file)
        if first_event_at is None and sightings.state["pending"]:
            first_event_at = time.time()

    sightings.finish()
    events = sightings.state["pending"]
    starts = sum(event["type"] == "start" for event in events)
    ends = sum(event["type"] == "end" for event in events)
    latency = None if first_event_at is None or first_visible_at is None else first_event_at - first_visible_at
    print(json.dumps({
        "clip": clip.name,
        "sampled_frames": decoded,
        "starts": starts,
        "ends": ends,
        "local_event_seconds": latency,
    }))
    if decoded == 0 or starts != expected or ends != expected:
        return False
    return expected == 0 or (latency is not None and 0 <= latency <= 5)


def main():
    parser = argparse.ArgumentParser(description="Replay three clips at normal speed without sending alerts.")
    parser.add_argument("clips_directory", type=Path)
    parser.add_argument("first_visible_deer_second", type=float)
    parser.add_argument("--ffmpeg", default="ffmpeg")
    args = parser.parse_args()
    if not math.isfinite(args.first_visible_deer_second) or args.first_visible_deer_second < 0:
        parser.error("Enter a nonnegative first visible deer timestamp in seconds.")

    cases = [
        (args.clips_directory / "deer.webm", 1, args.first_visible_deer_second),
        (args.clips_directory / "person.webm", 0, None),
        (args.clips_directory / "squirrel.webm", 0, None),
    ]
    for clip, _, _ in cases:
        if not clip.is_file():
            parser.error(f"Missing {clip}. Run fetch-clips.sh first.")

    model = load_model()
    with tempfile.TemporaryDirectory(prefix="deer-replay-") as directory:
        image_file = Path(directory) / "frame.jpg"
        results = [
            check_clip(clip, expected, first_visible, model, image_file, args.ffmpeg)
            for clip, expected, first_visible in cases
        ]

    return 0 if all(results) else 1


if __name__ == "__main__":
    raise SystemExit(main())
