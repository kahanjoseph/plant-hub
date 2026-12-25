import unittest

from app.Deer.run_model import first_seen


def rows(*scores):
    return [(number / 2, {"deer": score}) for number, score in enumerate(scores)]


class RunModelTest(unittest.TestCase):
    def test_first_seen_needs_two_checks_in_a_row(self):
        self.assertEqual(first_seen(rows(0.9, 0.1, 0.5, 0.5, 0.9), "deer", 0.5), 1.0)
        self.assertIsNone(first_seen(rows(0.9, 0.1, 0.9, 0.49), "deer", 0.5))
        self.assertIsNone(first_seen(rows(0.9), "deer", 0.5))


if __name__ == "__main__":
    unittest.main()
