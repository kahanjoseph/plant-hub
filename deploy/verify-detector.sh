#!/usr/bin/env bash
set -euo pipefail

if [[ $(id -u) -ne 0 || $# -ne 1 || ! $1 =~ ^[0-9]+(\.[0-9]+)?$ ]]; then
    printf 'Usage: sudo bash verify-detector.sh FIRST_VISIBLE_DEER_SECOND\n' >&2
    exit 2
fi

app=/opt/plants-app
data=/var/lib/plants-app
work="$data/detector"
systemd-run --wait --pipe --collect --uid=plants-app --gid=plants-app \
    --setenv=HOME="$data" --working-directory="$work" -p CPUQuota=180% \
    "$work/venv/bin/python" -B "$app/tests/Benchmarks/deer/replay.py" "$work/clips" "$1"

touch "$work/benchmarked"
printf 'Local acceptance passed for all three clips. Telegram delivery latency still needs a live test.\n'
