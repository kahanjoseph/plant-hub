"""Write the live deer detector's settings and (re)start it. Safe to re-run."""

import os
import re
import subprocess
from pathlib import Path

APP = Path("/opt/plants-app")
SETTINGS = Path("/etc/plants-app")
DATA = Path("/var/lib/plants-app")
SERVICE = "plants-deer-detector.service"


def main():
    import grp

    if os.getuid() != 0:
        raise SystemExit("Run on the Plants server with sudo.")
    if not (DATA / "detector/benchmarked").is_file() or not (SETTINGS / "detector-source").is_file():
        raise SystemExit("Verify the camera stream and pass the three model benchmarks first.")

    environment = (APP / ".env").read_text()
    ingest = re.search(r"^DEER_INGEST_TOKEN=([a-f0-9]{64})$", environment, re.MULTILINE)
    source = (SETTINGS / "detector-source").read_text().strip()
    if not ingest or source not in {"camera-01", "camera-01-sub"}:
        raise SystemExit("Camera and detector configuration could not be validated.")

    os.umask(0o077)
    detector_env = SETTINGS / "detector.env"
    temporary = detector_env.with_suffix(".env.next")
    temporary.unlink(missing_ok=True)
    with temporary.open("x") as file:
        file.write(
            f"DEER_INGEST_TOKEN={ingest[1]}\n"
            f"DEER_DETECT_STREAM=rtsp://127.0.0.1:18554/{source}\n"
            "DEER_INGEST_URL=http://127.0.0.1:18443/api/internal/deer/events\n"
            f"DEER_STATE_PATH={DATA}/detector/state.json\n"
        )
    os.chown(temporary, 0, grp.getgrnam("plants-app").gr_gid)
    temporary.chmod(0o640)
    temporary.replace(detector_env)

    subprocess.run(["systemctl", "enable", SERVICE], check=True)
    subprocess.run(["systemctl", "restart", SERVICE], check=True)
    print("Live deer detection is running.")
    if not re.search(r"^DEER_TELEGRAM_ENABLED=true$", environment, re.MULTILINE):
        print("Telegram alerts are off. Sightings are recorded but nobody is notified; run deploy/setup-telegram.py to turn them on.")


if __name__ == "__main__":
    main()
