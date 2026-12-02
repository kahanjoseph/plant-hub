import json
import tempfile
import unittest
from datetime import datetime
from pathlib import Path

from app.Deer import training_frames
from app.Deer.training_frames import (
    EVENT_GAP,
    HOURLY_FRAME_LIMIT,
    IDLE_INTERVAL,
    LATE_SAVE_INTERVAL,
    MAX_EVENT_SECONDS,
    MotionDetector,
    TrainingFrames,
    grid_sample,
    prune,
)

CELLS = 1000
QUIET = [100] * CELLS


def moving(changed=20, position=0):
    """A frame where `changed` cells differ strongly from the quiet background (2% of the grid by default)."""
    start = position * changed
    return [100] * start + [200] * changed + [100] * (CELLS - start - changed)


class Recorder:
    def __init__(self, directory, camera="camera-01", budget=10 ** 9):
        self.written = []
        self.directory = Path(directory)
        self.keeper = TrainingFrames(self.directory, camera, budget, self.write, clock=lambda: 0)

    def write(self, pixels, path):
        path.write_bytes(b"jpeg")
        self.written.append(path.name)

    def feed(self, frames):
        for observed, cells, confidence in frames:
            self.keeper.observe(observed, b"pixels", cells, confidence)

    def records(self):
        return [json.loads(line) for log in sorted(self.directory.rglob("frames.jsonl")) for line in log.read_text().splitlines()]


class GridSampleTest(unittest.TestCase):
    def test_reads_the_green_channel_on_a_coarse_grid(self):
        width, height = 4, 4
        pixels = bytes(value for index in range(width * height) for value in (0, index, 0))

        self.assertEqual(grid_sample(pixels, width, height, step=2), [0, 2, 8, 10])


class MotionDetectorTest(unittest.TestCase):
    def test_reports_small_changes_but_treats_a_whole_frame_change_as_lighting(self):
        detector = MotionDetector()
        self.assertEqual(detector.update(QUIET), 0.0)
        self.assertEqual(detector.update(moving()), 0.02)
        self.assertEqual(detector.update([250] * CELLS), 0.0)
        self.assertEqual(detector.update([250] * CELLS), 0.0)

    def test_learns_to_ignore_a_swaying_tree_but_still_sees_an_animal_elsewhere(self):
        detector = MotionDetector()
        detector.update(QUIET)
        for step in range(600):
            share = detector.update(moving(position=step % 2))
        self.assertEqual(share, 0.0)

        animal = moving()
        animal[500:520] = [200] * 20
        self.assertEqual(detector.update(animal), 0.02)


class TrainingFramesTest(unittest.TestCase):
    def test_keeps_the_frame_before_motion_and_one_frame_a_second_during_it(self):
        with tempfile.TemporaryDirectory() as directory:
            recorder = Recorder(directory)
            recorder.feed([(0, QUIET, 0.0), (10, QUIET, 0.0)])
            recorder.feed([(10.5 + step * 0.5, moving(), 0.4) for step in range(6)])

            reasons = [record["reason"] for record in recorder.records()]
            self.assertEqual(reasons, ["idle", "before_motion", "motion", "motion", "motion"])
            motion = [record for record in recorder.records() if record["reason"] != "idle"]
            self.assertEqual(len({record["event_id"] for record in motion}), 1)
            self.assertEqual(motion[1]["deer_confidence"], 0.4)
            self.assertTrue(all(name.startswith("camera-01_1970") for name in recorder.written))

    def test_ends_events_after_a_quiet_gap_and_splits_very_long_ones(self):
        with tempfile.TemporaryDirectory() as directory:
            recorder = Recorder(directory)
            recorder.feed([(0, QUIET, 0.0), (1, moving(), None), (1 + EVENT_GAP, QUIET, None), (30, moving(), None)])
            events = {record["event_id"] for record in recorder.records() if record["event_id"]}
            self.assertEqual(len(events), 2)

            # Motion that never stops: the event is cut so a new one starts.
            recorder = Recorder(directory + "/long")
            recorder.keeper.motion.update = lambda cells: 0.02
            recorder.feed([(second, QUIET, None) for second in range(0, MAX_EVENT_SECONDS + 3)])
            events = {record["event_id"] for record in recorder.records() if record["event_id"]}
            self.assertEqual(len(events), 2)

    def test_keeps_idle_frames_only_when_the_quiet_scene_changes(self):
        with tempfile.TemporaryDirectory() as directory:
            recorder = Recorder(directory)
            night = [30] * CELLS
            recorder.feed([(second, QUIET, 0.0) for second in range(0, IDLE_INTERVAL * 3, 60)])
            # Dusk: the camera switches to night shortly after an idle frame, then stays dark.
            switch = IDLE_INTERVAL * 3
            recorder.feed([(switch + second, night, 0.0) for second in range(0, IDLE_INTERVAL * 3, 60)])

            idle = [record["observed_at"] for record in recorder.records() if record["reason"] == "idle"]
            self.assertEqual(len(idle), 2)

    def test_thins_out_long_events_so_constant_motion_never_reaches_the_hourly_limit(self):
        with tempfile.TemporaryDirectory() as directory:
            recorder = Recorder(directory)
            recorder.keeper.motion.update = lambda cells: 0.02
            recorder.feed([(second, QUIET, None) for second in range(0, 3600)])

            self.assertLess(len(recorder.written), HOURLY_FRAME_LIMIT)
            saved = [datetime.fromisoformat(record["observed_at"]).timestamp() for record in recorder.records()]
            self.assertLessEqual(max(after - before for before, after in zip(saved, saved[1:])), LATE_SAVE_INTERVAL)

    def test_stops_saving_for_the_rest_of_the_hour_at_the_safety_limit(self):
        with tempfile.TemporaryDirectory() as directory:
            recorder = Recorder(directory)
            for index in range(HOURLY_FRAME_LIMIT + 100):
                recorder.keeper.save(index, b"pixels", 0.02, None, reason="motion")

            self.assertEqual(len(recorder.written), HOURLY_FRAME_LIMIT)


class PruneTest(unittest.TestCase):
    def test_removes_the_oldest_days_across_cameras_until_under_budget(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            for camera, day in (("camera-01", "2026-11-01"), ("camera-02", "2026-11-02"), ("camera-01", "2026-11-03")):
                (root / camera / day).mkdir(parents=True)
                (root / camera / day / "frame.jpg").write_bytes(b"x" * 100)

            self.assertEqual(prune(root, 150), 200)

            self.assertEqual([path.name for path in root.glob("*/*")], ["2026-11-03"])
            self.assertEqual(prune(root, 150), 0)


if __name__ == "__main__":
    unittest.main()
