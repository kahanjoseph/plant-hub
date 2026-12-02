"""Keep frames from every motion event (deer or not) as training data for a yard-specific deer model.

The detector already decodes every frame, so motion is found on a coarse grid of those pixels in plain Python
(no extra decoding, no numpy). Parts of the view that move all the time (trees, clouds, the camera's clock) are
learned per camera and ignored. Each motion event keeps a frame from just before it, one frame a second at first
and then one every ten seconds while it keeps moving. A quiet scene keeps an idle frame only when it looks
different from the last one (day/night, weather), so empty-scene examples don't pile up as duplicates. Frames go
to <root>/<camera>/<YYYY-MM-DD>/ with a frames.jsonl line each, and the oldest days are pruned to a disk budget.
"""

import json
import shutil
import time
from datetime import datetime, timezone
from pathlib import Path
from uuid import uuid4

GRID_STEP = 8  # Sample every 8th pixel in each direction: 120 x 68 cells for a 960 x 540 frame.
CHANGE_LEVEL = 25  # Brightness difference (0-255) that counts a cell as changed.
MOTION_SHARE = 0.004  # About 33 changed cells: a deer far across the lawn, not sensor noise.
LIGHTING_SHARE = 0.5  # Half the frame changing at once is the camera switching day/night or a flash.
BACKGROUND_RATE = 0.05  # How quickly the background absorbs slow changes (dusk, shadows).
BUSY_RATE = 0.001  # How quickly a cell is learned as always moving: a few minutes at the detector's pace.
BUSY_LEVEL = 0.1  # Ignore cells that changed in more than about a tenth of recent frames.
EVENT_GAP = 10  # Seconds without motion that end an event.
MAX_EVENT_SECONDS = 300  # Split long events (rain, a swaying branch) so one never fills the budget.
SAVE_INTERVAL = 1.0  # Seconds between kept frames at the start of an event.
EVENT_START_SECONDS = 15  # After this, frames are kept less often so a long event can't use up the hourly limit.
LATE_SAVE_INTERVAL = 10.0  # Seconds between kept frames later in an event.
SCENE_CHANGE_SHARE = 0.2  # Share of cells that must differ from the last idle frame (day/night, snow, rain).
IDLE_INTERVAL = 60 * 60  # Minimum seconds between empty-scene frames, so flickering light can't flood them.
HOURLY_FRAME_LIMIT = 900  # Safety cap for windy nights; resets each rolling hour.
PRUNE_CHECK_INTERVAL = 600


def grid_sample(pixels, width, height, step=GRID_STEP):
    """Return the green channel of every `step`-th pixel of an RGB24 frame as a flat list of 0-255 values."""
    stride = width * 3
    cells = []
    for y in range(0, height, step):
        start = y * stride + 1
        cells.extend(pixels[start:start + stride:3 * step])
    return cells


class MotionDetector:
    """Background-subtraction motion test on grid samples."""

    def __init__(self):
        self.background = None
        self.busy = None

    def update(self, cells):
        """Return the share of changed cells outside always-moving areas, or 0 for a lighting switch."""
        if self.background is None or len(self.background) != len(cells):
            self.background = [float(value) for value in cells]
            self.busy = [0.0] * len(cells)
            return 0.0

        changed = [abs(value - base) > CHANGE_LEVEL for value, base in zip(cells, self.background)]
        if sum(changed) / len(cells) >= LIGHTING_SHARE:
            self.background = [float(value) for value in cells]
            return 0.0

        rate = BACKGROUND_RATE
        self.background = [base + (value - base) * rate for value, base in zip(cells, self.background)]
        share = sum(change and busy < BUSY_LEVEL for change, busy in zip(changed, self.busy)) / len(cells)
        self.busy = [busy + (change - busy) * BUSY_RATE for change, busy in zip(changed, self.busy)]
        return share


class TrainingFrames:
    """Decide which frames to keep and write them with their metadata."""

    def __init__(self, root, camera, budget_bytes, write_image, clock=time.time):
        self.root = Path(root)
        self.camera = camera
        self.budget_bytes = budget_bytes
        self.write_image = write_image
        self.clock = clock
        self.motion = MotionDetector()
        self.event = None
        self.previous = None
        self.last_idle = None
        self.recent_saves = []
        self.last_prune = None

    def observe(self, observed, pixels, cells, deer_confidence):
        """Feed one decoded frame; keeps it when the event and idle rules say so."""
        share = self.motion.update(cells)
        moving = share >= MOTION_SHARE

        if self.event and (observed - self.event["last_motion"] >= EVENT_GAP
                           or observed - self.event["started"] >= MAX_EVENT_SECONDS):
            self.event = None

        if moving:
            if self.event is None:
                self.event = {"id": str(uuid4()), "started": observed, "last_motion": observed, "last_saved": None}
                if self.previous is not None:
                    self.save(*self.previous, reason="before_motion")
            self.event["last_motion"] = observed

        if moving and self.save_due(observed):
            self.save(observed, pixels, share, deer_confidence, reason="motion")
            self.event["last_saved"] = observed
        elif self.event is None and self.scene_changed(observed, cells):
            self.save(observed, pixels, share, deer_confidence, reason="idle")
            self.last_idle = (observed, cells)

        self.previous = (observed, pixels, share, deer_confidence)

    def save_due(self, observed):
        """True when the current event should keep another frame: often at its start, then less often."""
        if self.event["last_saved"] is None:
            return True
        early = observed - self.event["started"] < EVENT_START_SECONDS
        return observed - self.event["last_saved"] >= (SAVE_INTERVAL if early else LATE_SAVE_INTERVAL)

    def scene_changed(self, observed, cells):
        """True for the first quiet frame, then only when the empty scene looks different from the last idle frame."""
        if self.last_idle is None:
            return True
        idle_at, idle_cells = self.last_idle
        if len(idle_cells) != len(cells):
            return True
        if observed - idle_at < IDLE_INTERVAL:
            return False
        changed = sum(abs(value - base) > CHANGE_LEVEL for value, base in zip(cells, idle_cells))
        return changed / len(cells) >= SCENE_CHANGE_SHARE

    def save(self, observed, pixels, share, deer_confidence, reason):
        hour_ago = observed - 3600
        self.recent_saves = [moment for moment in self.recent_saves if moment > hour_ago]
        if len(self.recent_saves) >= HOURLY_FRAME_LIMIT:
            return
        self.recent_saves.append(observed)

        moment = datetime.fromtimestamp(observed, timezone.utc)
        folder = self.root / self.camera / moment.strftime("%Y-%m-%d")
        folder.mkdir(parents=True, exist_ok=True)
        name = f"{self.camera}_{moment:%Y%m%dT%H%M%S}_{moment.microsecond // 1000:03d}_{reason}.jpg"
        self.write_image(pixels, folder / name)
        record = {
            "file": name,
            "camera": self.camera,
            "observed_at": moment.isoformat(),
            "reason": reason,
            "event_id": self.event["id"] if self.event else None,
            "motion_share": round(share, 5),
            "deer_confidence": deer_confidence,
        }
        with (folder / "frames.jsonl").open("a") as log:
            log.write(json.dumps(record) + "\n")

        now = self.clock()
        if self.last_prune is None or now - self.last_prune >= PRUNE_CHECK_INTERVAL:
            self.last_prune = now
            prune(self.root, self.budget_bytes)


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
