"""Set or change the Telegram bot that receives deer alerts. Safe to re-run."""

import getpass
import os
import re
import subprocess
from pathlib import Path

APP = Path("/opt/plants-app")


def set_env_values(text, values):
    """Return the .env text with each key set to its value, replacing an existing line or appending a new one."""
    for key, value in values.items():
        line = f"{key}={value}"
        pattern = re.compile(rf"^{re.escape(key)}=.*$", re.MULTILINE)
        if pattern.search(text):
            text = pattern.sub(lambda _: line, text)
        else:
            text = text if text.endswith("\n") or not text else text + "\n"
            text += line + "\n"
    return text


def write_env(path, text):
    """Atomically rewrite the file behind path, following the release symlink and keeping its owner and mode."""
    target = path.resolve()
    current = target.stat()
    temporary = target.with_name(target.name + ".next")
    temporary.unlink(missing_ok=True)
    with temporary.open("x") as file:
        file.write(text)
    os.chown(temporary, current.st_uid, current.st_gid)
    temporary.chmod(current.st_mode & 0o777)
    temporary.replace(target)


def main():
    if os.getuid() != 0:
        raise SystemExit("Run on the Plants server with sudo.")
    environment = APP / ".env"
    if not environment.exists():
        raise SystemExit("Install Plants App before configuring Telegram.")

    token = getpass.getpass("Telegram bot token: ").strip()
    chat = input("Telegram private chat ID: ").strip()
    if not re.fullmatch(r"[0-9]+:[A-Za-z0-9_-]+", token) or not re.fullmatch(r"[1-9][0-9]*", chat):
        raise SystemExit("Enter a valid bot token and a private chat ID.")

    os.umask(0o077)
    write_env(environment, set_env_values(environment.read_text(), {
        "DEER_TELEGRAM_ENABLED": "true",
        "DEER_TELEGRAM_TOKEN": token,
        "DEER_TELEGRAM_CHAT_ID": chat,
    }))
    subprocess.run(["systemctl", "restart", "plants-app-queue@deer-alerts.service"], check=True)
    print("Telegram alerts are configured.")


if __name__ == "__main__":
    main()
