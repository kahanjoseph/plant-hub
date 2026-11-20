import argparse
import getpass
import grp
import os
import re
import subprocess
from pathlib import Path

APP = Path("/opt/plants-app")
SETTINGS = Path("/etc/plants-app")
DATA = Path("/var/lib/plants-app")


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--configure-only", action="store_true", help="Configure the alert worker for a replay test.")
    args = parser.parse_args()
    if os.getuid() != 0:
        raise SystemExit("Run on the Plants server with sudo.")
    if not (DATA / "detector/benchmarked").is_file() or not (SETTINGS / "detector-source").is_file():
        raise SystemExit("Verify the camera stream and pass the three model benchmarks first.")
    detector_env = SETTINGS / "detector.env"
    if detector_env.exists():
        raise SystemExit("Telegram and the detector are already configured.")
    environment = APP / ".env"
    original = environment.read_text()
    ingest = re.search(r"^DEER_INGEST_TOKEN=([a-f0-9]{64})$", original, re.MULTILINE)
    source = (SETTINGS / "detector-source").read_text().strip()
    if not ingest or source not in {"camera-01", "camera-01-sub"}:
        raise SystemExit("Camera and detector configuration could not be validated.")
    token = getpass.getpass("Telegram bot token: ").strip()
    chat = input("Telegram private chat ID: ").strip()
    if not re.fullmatch(r"[0-9]+:[A-Za-z0-9_-]+", token) or not re.fullmatch(r"[1-9][0-9]*", chat):
        raise SystemExit("Enter a valid bot token and a private chat ID.")

    os.umask(0o077)
    group = grp.getgrnam("plants-app").gr_gid
    with detector_env.open("x") as file:
        file.write(
            f"DEER_INGEST_TOKEN={ingest[1]}\n"
            f"DEER_DETECT_STREAM=rtsp://127.0.0.1:18554/{source}\n"
            "DEER_INGEST_URL=http://127.0.0.1:18443/api/internal/deer/events\n"
            f"DEER_STATE_PATH={DATA}/detector/state.json\n"
        )
    os.chown(detector_env, 0, group)
    detector_env.chmod(0o640)
    next_environment = APP / ".env.deer-next"
    with next_environment.open("x") as file:
        file.write(
            original.replace("DEER_TELEGRAM_ENABLED=false", "DEER_TELEGRAM_ENABLED=true")
            + f"\nDEER_TELEGRAM_TOKEN={token}\nDEER_TELEGRAM_CHAT_ID={chat}\n"
        )
    os.chown(next_environment, 0, group)
    next_environment.chmod(0o640)
    next_environment.replace(environment)
    subprocess.run(["systemctl", "restart", "plants-app-queue@deer-alerts.service"], check=True)
    if args.configure_only:
        print("The Telegram alert worker is configured for the replay test.")
    else:
        subprocess.run(["systemctl", "enable", "--now", "plants-deer-detector.service"], check=True)
        print("Live deer detection and Telegram delivery are enabled.")


if __name__ == "__main__":
    main()
