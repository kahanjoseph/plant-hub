"""Run one model over a saved clip and print what it saw, and how fast, as JSON.

Without --weights it runs the live detector's SpeciesNet model. Weights are YOLO models exported to TorchScript.
"""

import argparse
import json
import os
import subprocess
import tempfile
import time
from pathlib import Path

try:
    from app.Deer.detect import FPS, HEIGHT, WIDTH, classify, deer_confidence, load_model, species_guesses
    from app.Deer.training_frames import is_human
except ImportError:  # Run as a script by the queue worker, with app/Deer on sys.path.
    from detect import FPS, HEIGHT, WIDTH, classify, deer_confidence, load_model, species_guesses
    from training_frames import is_human

KINDS = ("deer", "person")


def clip_frames(clip, ffmpeg, checks_per_second=FPS):
    """Yield (second, RGB pixels) through the clip."""
    size = WIDTH * HEIGHT * 3
    command = [
        ffmpeg, "-nostdin", "-loglevel", "error", "-threads", "2", "-i", str(clip), "-an",
        "-vf", f"fps={checks_per_second},scale={WIDTH}:{HEIGHT}", "-pix_fmt", "rgb24", "-f", "rawvideo", "-",
    ]
    with subprocess.Popen(command, stdout=subprocess.PIPE) as decoder:
        number = 0
        while len(pixels := decoder.stdout.read(size)) == size:
            yield number / checks_per_second, pixels
            number += 1
    if decoder.returncode != 0 or number == 0:
        raise SystemExit("FFmpeg could not read the clip.")


def speciesnet(image_file):
    model = load_model()

    def score(pixels):
        prediction = classify(model, pixels, image_file)
        label, confidence = next(iter(species_guesses(prediction)), ("", 0.0))
        return {"deer": deer_confidence(prediction) or 0.0, "person": confidence if is_human(label) else 0.0}

    return score


def yolo(weights):
    import numpy
    import torch

    torch.set_num_threads(2)
    details = {"config.txt": ""}
    model = torch.jit.load(weights, map_location="cpu", _extra_files=details).eval()
    details = json.loads(details["config.txt"])
    height, width = details["imgsz"]
    classes = {name: int(number) for number, name in details["names"].items()}
    scale = min(width / WIDTH, height / HEIGHT)
    inner_height, inner_width = round(HEIGHT * scale), round(WIDTH * scale)
    top, left = (height - inner_height) // 2, (width - inner_width) // 2

    def score(pixels):
        image = torch.from_numpy(numpy.frombuffer(pixels, numpy.uint8).reshape(HEIGHT, WIDTH, 3).copy())
        image = image.permute(2, 0, 1)[None].float() / 255
        image = torch.nn.functional.interpolate(image, (inner_height, inner_width), mode="bilinear", align_corners=False)
        padding = (left, width - inner_width - left, top, height - inner_height - top)
        image = torch.nn.functional.pad(image, padding, value=114 / 255)
        with torch.inference_mode():
            best = model(image)[0, 4:].amax(1)
        return {kind: float(best[classes[kind]]) for kind in KINDS}

    return score


def first_seen(rows, kind, threshold):
    """The second of the first two checks in a row at or above the threshold, or None."""
    for (second, scores), (_, following) in zip(rows, rows[1:]):
        if min(scores[kind], following[kind]) >= threshold:
            return second
    return None


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("clip", type=Path)
    parser.add_argument("--weights")
    parser.add_argument("--checks-per-second", type=float, default=FPS)
    parser.add_argument("--deer", type=float, required=True, help="Confidence that counts as a deer.")
    parser.add_argument("--person", type=float, required=True, help="Confidence that counts as a person.")
    parser.add_argument("--ffmpeg", default="ffmpeg")
    args = parser.parse_args()

    if hasattr(os, "nice"):
        os.nice(15)  # The live detector goes first.

    with tempfile.TemporaryDirectory(prefix="deer-model-") as directory:
        score = yolo(args.weights) if args.weights else speciesnet(Path(directory) / "frame.jpg")
        for _ in range(3):
            score(bytes(WIDTH * HEIGHT * 3))  # The first runs are slower and would spoil the speed.
        rows, spent = [], 0.0
        for second, pixels in clip_frames(args.clip, args.ffmpeg, args.checks_per_second):
            started = time.perf_counter()
            scores = score(pixels)
            spent += time.perf_counter() - started
            rows.append((second, scores))

    print(json.dumps({
        "fps": round(len(rows) / spent, 2),
        **{kind: {
            "second": first_seen(rows, kind, getattr(args, kind)),
            "confidence": round(max(scores[kind] for _, scores in rows), 4),
        } for kind in KINDS},
    }))


if __name__ == "__main__":
    main()
