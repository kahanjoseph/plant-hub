#!/usr/bin/env bash
set -euo pipefail

if [[ $# -ne 1 ]]; then
    printf 'Usage: bash fetch-clips.sh CLIPS_DIRECTORY\n' >&2
    exit 2
fi

clips=$1
mkdir -p -- "$clips"
curl -fLsS --retry 2 --remove-on-error -o "$clips/deer.webm" \
    'https://upload.wikimedia.org/wikipedia/commons/2/22/White-tailed_Deer_at_National_Elk_Refuge_%281%29.webm'
curl -fLsS --retry 2 --remove-on-error -o "$clips/person.webm" \
    'https://upload.wikimedia.org/wikipedia/commons/a/ae/Video_Codec_Test_pedestrian_area_1080p25.y4m.webm'
curl -fLsS --retry 2 --remove-on-error -o "$clips/squirrel.webm" \
    'https://upload.wikimedia.org/wikipedia/commons/d/d8/Grey_squirrel_video.webm'
