import json
import tempfile
import unittest
from pathlib import Path

from app.Deer.training_frames import DAILY_LIMITS, VISIT_GAP, VISIT_LIMIT, TrainingFrames, photo_kind, prune

BLANK = "id;;;;;;blank"
VEHICLE = "id;;;;;;vehicle"
HUMAN = "id;mammalia;primates;hominidae;homo;sapiens;human"
DEER = "id;mammalia;cetartiodactyla;cervidae;odocoileus;virginianus;white-tailed deer"
RABBIT = "id;mammalia;lagomorpha;leporidae;sylvilagus;floridanus;eastern cottontail"
BIRD = "id;aves;;;;;bird"


class PhotoKindTest(unittest.TestCase):
    def test_sorts_guesses_into_photo_kinds(self):
        cases = [
            ([(BLANK, 0.7), (DEER, 0.19)], "deer"),
            ([(RABBIT, 0.8), (DEER, 0.01)], "animal"),
            ([(BIRD, 0.6)], "animal"),
            ([("id;;;;;;animal", 0.6)], "animal"),
            ([(BLANK, 0.97), (DEER, 0.01)], "empty"),
            ([(BLANK, 0.6), (HUMAN, 0.3)], None),
            ([(HUMAN, 0.9)], None),
            ([(VEHICLE, 0.9)], None),
            ([], None),
        ]
        for guesses, kind in cases:
            with self.subTest(guesses=guesses):
                self.assertEqual(photo_kind(guesses), kind)


class TrainingFramesTest(unittest.TestCase):
    def setUp(self):
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.root = Path(directory.name)
        self.keeper = self.start()

    def start(self):
        return TrainingFrames(self.root, "camera-01", 10 ** 9, lambda pixels, path: path.write_bytes(pixels))

    def feed(self, seconds, label, score=0.95):
        for second in seconds:
            self.keeper.observe(second, b"jpeg", [(label, score)])

    def kinds(self):
        return [json.loads(line)["kind"] for log in self.root.rglob("frames.jsonl") for line in log.read_text().splitlines()]

    def test_keeps_a_photo_every_ten_seconds_up_to_the_visit_limit(self):
        self.feed(range(0, 30), DEER)
        self.assertEqual(self.kinds(), ["deer"] * 3)

        self.feed(range(30, 1000), DEER)
        self.assertEqual(len(self.kinds()), VISIT_LIMIT)

        self.feed([999 + VISIT_GAP], DEER)
        self.assertEqual(len(self.kinds()), VISIT_LIMIT + 1)

    def test_keeps_four_empty_scenes_a_day_and_ignores_people_and_vehicles(self):
        self.feed(range(0, 24 * 3600, 60), BLANK)
        self.feed(range(0, 3600, 60), HUMAN)
        self.feed(range(0, 3600, 60), VEHICLE)

        self.assertEqual(self.kinds(), ["empty"] * 4)

    def test_daily_limit_survives_a_restart_and_leaves_room_for_deer(self):
        self.feed(range(0, 90 * 120, 120), RABBIT)
        self.keeper = self.start()
        self.feed(range(20000, 20000 + 20 * 120, 120), RABBIT)
        self.feed([30000], DEER)

        self.assertEqual(self.kinds().count("animal"), DAILY_LIMITS["animal"])
        self.assertEqual(self.kinds().count("deer"), 1)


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
