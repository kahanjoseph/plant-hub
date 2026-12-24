"""Keep a small set of photos for training a yard deer model: possible deer, people, other animals and a few empty scenes.

What to keep comes from the SpeciesNet guesses the detector already makes for every frame. Photos go to
<root>/<camera>/<YYYY-MM-DD>/ with a frames.jsonl line each, and the oldest days are pruned to a disk budget.
"""

import json
import shutil
from datetime import datetime, timezone
from pathlib import Path

DEER_CONFIDENCE = 0.05  # Low on purpose: the deer SpeciesNet is unsure about are the most useful to train on.
EMPTY_CONFIDENCE = 0.9  # An empty example must clearly be empty.
SAVE_INTERVAL = 10  # Seconds between photos of one visit.
VISIT_GAP = 60  # Seconds without a kind of animal that end its visit.
VISIT_LIMIT = 20
EMPTY_INTERVAL = 6 * 3600
DAILY_LIMITS = {"deer": 100, "person": 100, "animal": 96, "empty": 4}


def is_human(label):
    return label.casefold().rsplit(";", 1)[-1] == "human"


def is_animal(label):
    """Whether a SpeciesNet label names an animal, deer included, rather than a person, a vehicle or an empty scene."""
    names = label.casefold().split(";")
    return names[-1] == "animal" or (len(names) >= 5 and names[1] != "" and names[4] != "homo")


def photo_kind(guesses):
    """Sort a frame's (label, score) guesses, best first, into "deer", "person", "animal", "empty" or None (vehicles)."""
    if not guesses:
        return None
    taxonomies = [(label.casefold().split(";"), score) for label, score in guesses]
    if any(len(names) >= 5 and names[4] == "odocoileus" and score >= DEER_CONFIDENCE for names, score in taxonomies):
        return "deer"

    label, score = guesses[0]
    if taxonomies[0][0][-1] == "blank":
        return "empty" if score >= EMPTY_CONFIDENCE else None
    if is_human(label):
        return "person"
    return "animal" if is_animal(label) else None


class TrainingFrames:
    """Decide which photos to keep and write them with their metadata."""

    def __init__(self, root, camera, budget_bytes, write_image):
        self.root = Path(root)
        self.camera = camera
        self.budget_bytes = budget_bytes
        self.write_image = write_image
        self.visits = {}
        self.last_empty = None

    def observe(self, observed, pixels, guesses):
        """Feed one classified frame; keeps it when the visit, empty-scene and daily limits allow."""
        kind = photo_kind(guesses)
        if kind is None or not self.due(kind, observed):
            return

        moment = datetime.fromtimestamp(observed, timezone.utc)
        folder = self.root / self.camera / moment.strftime("%Y-%m-%d")
        if len(list(folder.glob(f"*_{kind}.jpg"))) >= DAILY_LIMITS[kind]:
            return

        folder.mkdir(parents=True, exist_ok=True)
        name = f"{self.camera}_{moment:%Y%m%dT%H%M%S}_{moment.microsecond // 1000:03d}_{kind}.jpg"
        self.write_image(pixels, folder / name)
        record = {
            "file": name,
            "camera": self.camera,
            "observed_at": moment.isoformat(),
            "kind": kind,
            "guesses": [{"label": label, "score": round(score, 4)} for label, score in guesses],
        }
        with (folder / "frames.jsonl").open("a") as log:
            log.write(json.dumps(record) + "\n")
        prune(self.root, self.budget_bytes)

    def due(self, kind, observed):
        """Apply the per-visit pace to animals and the six-hour pace to empty scenes."""
        if kind == "empty":
            if self.last_empty is not None and observed - self.last_empty < EMPTY_INTERVAL:
                return False
            self.last_empty = observed
            return True

        visit = self.visits.get(kind)
        if visit is None or observed - visit["seen"] >= VISIT_GAP:
            visit = self.visits[kind] = {"saved": None, "count": 0}
        visit["seen"] = observed
        if visit["count"] >= VISIT_LIMIT or (visit["saved"] is not None and observed - visit["saved"] < SAVE_INTERVAL):
            return False
        visit["saved"] = observed
        visit["count"] += 1
        return True


def prune(root, budget_bytes):
    """Delete the oldest day folders (across cameras) until the frames fit the budget. Returns bytes removed."""
    days = []
    for camera in Path(root).iterdir() if Path(root).is_dir() else []:
        for day in camera.iterdir() if camera.is_dir() else []:
            if day.is_dir():
                size = sum(file.stat().st_size for file in day.iterdir() if file.is_file())
                days.append((day.name, str(day), size))
    total = sum(size for *_, size in days)
    removed = 0
    for _, path, size in sorted(days):
        if total - removed <= budget_bytes:
            break
        shutil.rmtree(path, ignore_errors=True)
        removed += size
    return removed
