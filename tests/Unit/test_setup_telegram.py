import importlib.util
import os
import tempfile
import unittest
from pathlib import Path

SCRIPT = Path(__file__).resolve().parents[2] / "deploy/setup-telegram.py"
specification = importlib.util.spec_from_file_location("setup_telegram", SCRIPT)
setup_telegram = importlib.util.module_from_spec(specification)
specification.loader.exec_module(setup_telegram)


class SetupTelegramTest(unittest.TestCase):
    def test_replaces_existing_values_and_appends_missing_ones(self):
        original = "APP_NAME=Plants\nDEER_TELEGRAM_ENABLED=false\nDEER_TELEGRAM_TOKEN=1:old\n"

        updated = setup_telegram.set_env_values(original, {
            "DEER_TELEGRAM_ENABLED": "true",
            "DEER_TELEGRAM_TOKEN": "2:new",
            "DEER_TELEGRAM_CHAT_ID": "42",
        })

        self.assertEqual(
            updated,
            "APP_NAME=Plants\nDEER_TELEGRAM_ENABLED=true\nDEER_TELEGRAM_TOKEN=2:new\nDEER_TELEGRAM_CHAT_ID=42\n",
        )
        self.assertEqual(setup_telegram.set_env_values(updated, {"DEER_TELEGRAM_CHAT_ID": "42"}), updated)

    def test_writes_through_the_release_symlink(self):
        with tempfile.TemporaryDirectory() as directory:
            baseline = Path(directory) / "baseline.env"
            baseline.write_text("APP_NAME=Plants\n")
            release_link = Path(directory) / ".env"
            try:
                release_link.symlink_to(baseline)
            except OSError:
                self.skipTest("Creating symlinks is not permitted here.")

            setup_telegram.write_env(release_link, "APP_NAME=Plants\nDEER_TELEGRAM_ENABLED=true\n")

            self.assertTrue(release_link.is_symlink())
            self.assertEqual(baseline.read_text(), "APP_NAME=Plants\nDEER_TELEGRAM_ENABLED=true\n")
            self.assertEqual(sorted(os.listdir(directory)), [".env", "baseline.env"])
