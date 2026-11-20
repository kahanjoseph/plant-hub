import getpass
import grp
import json
import os
import re
import shutil
import subprocess
import tempfile
import time
from ipaddress import IPv4Address
from pathlib import Path
from urllib.parse import quote

APP = Path("/opt/plants-app")
SETTINGS = Path("/etc/plants-app")
RECORDINGS = Path("/var/lib/plants-app/recordings")
SERVICE_GROUP = grp.getgrnam("plants-app").gr_gid
RECORDER = APP / "bin/mediamtx"
STORAGE_RESERVE = 30 * 1024**3


def probe(path):
    command = [
        "ffprobe", "-v", "error", "-rtsp_transport", "tcp", "-select_streams", "v:0",
        "-show_entries", "stream=codec_name,width,height", "-of", "json",
        f"rtsp://127.0.0.1:18557/{path}",
    ]
    for _ in range(3):
        try:
            result = subprocess.run(command, capture_output=True, timeout=8, check=True)
            streams = json.loads(result.stdout)["streams"]
            if streams and streams[0].get("width"):
                return streams[0]
        except (subprocess.CalledProcessError, subprocess.TimeoutExpired):
            time.sleep(1)
    return None


def config(main, sub=None, record=False):
    path_settings = (
        "    record: yes\n"
        f"    recordPath: {RECORDINGS}/%path/%Y-%m-%d_%H-%M-%S-%f_%z\n"
        "    recordPartDuration: 1s\n"
        "    recordSegmentDuration: 30s\n"
        "    recordDeleteAfter: 48h\n"
    )
    ports = "playback: yes\nplaybackAddress: 127.0.0.1:19996\n" if record else ""
    result = (
        f"rtspAddress: 127.0.0.1:{18554 if record else 18557}\n"
        "rtspTransports: [tcp]\nrtmp: no\nhls: no\nwebrtc: no\nsrt: no\nmoq: no\n"
        f"{ports}paths:\n  camera-01:\n    source: {json.dumps(main)}\n    rtspTransport: tcp\n"
    )
    if record:
        result += path_settings
    if sub:
        result += f"  camera-01-sub:\n    source: {json.dumps(sub)}\n    rtspTransport: tcp\n"
    return result


def check_recording_space(bitrate):
    required = bitrate * 1000 * 172800 * 11 // 80
    free = shutil.disk_usage(RECORDINGS).free
    host = RECORDINGS.parent
    if RECORDINGS.stat().st_dev == host.stat().st_dev:
        needed = required + STORAGE_RESERVE
        if free < needed:
            raise SystemExit(f"The 48-hour archive plus the host and clip reserves needs {needed / 1024**3:.1f} GiB free.")
    else:
        if free < required:
            raise SystemExit(f"The 48-hour archive needs {required / 1024**3:.1f} GiB free on the recordings volume.")
        if shutil.disk_usage(host).free < STORAGE_RESERVE:
            raise SystemExit("The host and clip reserves need 30 GiB free on the Plants data volume.")


def main():
    if os.getuid() != 0:
        raise SystemExit("Run on the Plants server with sudo.")
    target = SETTINGS / "mediamtx.yml"
    if target.exists():
        raise SystemExit("The recorder is already configured.")

    bitrate = input("Camera 01 maximum main-stream bitrate, in kb/s: ").strip()
    if not re.fullmatch(r"[1-9][0-9]{0,6}", bitrate):
        raise SystemExit("Enter the maximum bitrate shown in the camera's Video/Audio settings.")
    check_recording_space(int(bitrate))

    try:
        address = IPv4Address(input("Camera IPv4 address: ").strip())
    except ValueError as error:
        raise SystemExit("Enter the camera's IPv4 address.") from error

    username = input("Camera streaming username: ").strip()
    password = getpass.getpass("Camera streaming password: ")
    if not username or not password:
        raise SystemExit("Streaming credentials are required.")
    auth = f"{quote(username, safe='')}:{quote(password, safe='')}"
    source = f"rtsp://{auth}@{address}:554/Streaming/Channels"
    main_source, sub_source = f"{source}/101", f"{source}/102"

    os.umask(0o077)
    with tempfile.TemporaryDirectory(prefix="plants-camera-") as directory:
        config_file = Path(directory) / "probe.yml"
        config_file.write_text(config(main_source, sub_source))
        with subprocess.Popen([str(RECORDER), str(config_file)], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL) as relay:
            try:
                time.sleep(1)
                if relay.poll() is not None:
                    raise SystemExit("The private stream probe could not start.")
                video = probe("camera-01")
                if not video:
                    raise SystemExit("Camera 01 did not provide a decodable main stream. Check the camera address and permissions.")
                if video["codec_name"] != "h264":
                    raise SystemExit("Set the camera main-stream encoding to standard H.264 for browser playback and retry.")
                if not probe("camera-01-sub"):
                    sub_source = None
            finally:
                relay.terminate()

    with target.open("x") as file:
        file.write(config(main_source, sub_source, record=True))
    os.chown(target, 0, SERVICE_GROUP)
    target.chmod(0o640)
    with (SETTINGS / "detector-source").open("x") as file:
        file.write("camera-01-sub\n" if sub_source else "camera-01\n")
    subprocess.run([
        "systemctl", "enable", "--now", "plants-camera-recorder.service", "plants-camera-live.service",
    ], check=True)
    print(f"Camera 01 verified at {video['width']} × {video['height']}. The 48-hour recorder is running.")


if __name__ == "__main__":
    main()
