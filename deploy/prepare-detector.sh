#!/usr/bin/env bash
set -euo pipefail

if [[ $(id -u) -ne 0 ]]; then
    printf 'Run on the Plants server with sudo.\n' >&2
    exit 1
fi

app=/opt/plants-app
data=/var/lib/plants-app
cd "$data/detector"

detector_user() {
    runuser -u plants-app -- env HOME="$data" "$@"
}

detector_user python3 -m venv venv
detector_user ./venv/bin/python -m pip install --index-url https://download.pytorch.org/whl/cpu torch torchvision
detector_user ./venv/bin/python -m pip install speciesnet==5.0.6
detector_user bash "$app/tests/Benchmarks/deer/fetch-clips.sh" "$PWD/clips"
printf 'Benchmark inputs are ready. Run deploy/verify-detector.sh with the first visible deer timestamp in seconds.\n'
