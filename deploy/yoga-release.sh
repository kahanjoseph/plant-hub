#!/usr/bin/env bash
set -euo pipefail
umask 077

root=${PLANTS_DEPLOY_ROOT:-}
live=$root/opt/plants-app
releases=$root/opt/plants-app-releases
baseline=$releases/baseline
state=${STATE_DIRECTORY:?Run through plants-app-deploy.service}
credential=${CREDENTIALS_DIRECTORY:?Missing systemd credentials}/github-token
settings=$root/etc/plants-app
ca=$root/var/lib/plants-app/caddy/caddy/pki/authorities/local/root.crt
api=https://api.github.com/repos/kahanjoseph/plant-hub/actions
account=plants-app
php_service=plants-app-php.service
workers=(plants-app-queue@deer-alerts.service plants-app-queue@deer-clips.service plants-app-queue@deer-deterrents.service plants-app-queue@deer-fence.service)

exec 9>"$state/deploy.lock"
flock -n 9 || exit 0

github() {
    # Read the authorization header from a pipe so the token stays out of curl's arguments.
    {
        printf 'Authorization: Bearer '
        cat "$credential"
    } | curl --fail --silent --show-error --location --proto '=https' --proto-redir '=https' \
        --connect-timeout 10 --max-time 180 --header @- --header 'Accept: application/vnd.github+json' "$api/$1"
}

artisan() {
    local release=$1
    shift
    (cd "$release" && runuser -u "$account" -- /usr/bin/php artisan "$@" --no-interaction)
}

health() {
    local origin
    origin=$(<"$settings/deploy-health-origin")
    curl --fail-early --fail --silent --show-error --retry 4 --retry-all-errors --retry-delay 2 \
        --max-time 10 --cacert "$ca" "$origin/up" "$origin/login" >/dev/null
}

point_live_at() {
    ln -sfn "$1" "$releases/.next"
    mv -Tf "$releases/.next" "$live"
}

workflow=$(github 'workflows/tests.yml/runs?branch=main&event=push&per_page=1')
run=$(jq -c '.workflow_runs[0] // empty' <<< "$workflow")
[[ -n $run ]] || exit 0
jq -e '.event == "push" and .head_branch == "main" and .conclusion == "success"' <<< "$run" >/dev/null || exit 0
sha=$(jq -r '.head_sha' <<< "$run")
run_id=$(jq -r '.id' <<< "$run")
[[ $sha =~ ^[0-9a-f]{40}$ && $run_id =~ ^[0-9]+$ ]]

release=$releases/$sha
[[ $(readlink "$live" || true) != "$release" ]] || exit 0
[[ ! -e $state/failed-$sha ]] || exit 0

artifact=$(github "runs/$run_id/artifacts?name=plants-yoga-$sha" | jq -ce \
    --arg name "plants-yoga-$sha" '[.artifacts[] | select(.name == $name and .expired == false)] | if length == 1 then .[0] else empty end')
artifact_id=$(jq -r '.id' <<< "$artifact")
digest=$(jq -r '.digest' <<< "$artifact")
[[ $artifact_id =~ ^[0-9]+$ && $digest =~ ^sha256:[0-9a-f]{64}$ ]]

install -d -m 0750 -o root -g "$account" "$releases"
work=$(mktemp -d "$state/download.XXXXXXXX")
candidate=
previous=
paused=0
maintenance=0
switched=0
complete=0
extra_services=()

cleanup() {
    local status=$?
    trap - EXIT
    set +e
    if (( ! complete && (paused || maintenance || switched) )); then
        printf 'Release %s failed. Restoring the previous application.\n' "$sha" >&2
        touch "$state/failed-$sha"
        if (( switched )) && [[ -d $previous && ( ! -e $live || -L $live ) ]]; then
            point_live_at "$previous" || printf 'Could not restore the previous release link.\n' >&2
        fi
        if (( maintenance )); then
            artisan "$live" up || printf 'Could not lift maintenance mode.\n' >&2
        fi
        systemctl restart "$php_service" "${workers[@]}" "${extra_services[@]}" || \
            printf 'Could not restart all Plants App services.\n' >&2
        health || printf 'The previous application did not pass its health check.\n' >&2
    fi
    if [[ -n $candidate ]]; then
        rm -rf -- "$candidate"
    fi
    rm -rf -- "$work"
    exit "$status"
}

trap cleanup EXIT
trap 'exit 143' TERM
trap 'exit 130' INT

github "artifacts/$artifact_id/zip" > "$work/artifact.zip"
printf '%s  %s\n' "${digest#sha256:}" "$work/artifact.zip" | sha256sum --check --status
python3 - "$work/artifact.zip" > "$work/release.tar.gz" <<'PY'
import shutil
import sys
import zipfile

with zipfile.ZipFile(sys.argv[1]) as artifact:
    if artifact.namelist() != ["plants-release.tar.gz"]:
        raise SystemExit("Unexpected contents in the release artifact.")
    with artifact.open("plants-release.tar.gz") as release:
        shutil.copyfileobj(release, sys.stdout.buffer)
PY

if [[ -L $live ]]; then
    previous=$(readlink -f "$live")
    [[ $previous == "$releases/"* && -d $baseline ]]
else
    [[ -d $live && ! -e $baseline ]]
    previous=$baseline
fi

candidate=$(mktemp -d "$releases/.incoming.XXXXXXXX")
chown "$account:$account" "$candidate"
runuser -u "$account" -- tar --extract --gzip --file=- --directory="$candidate" \
    --no-same-owner --no-same-permissions < "$work/release.tar.gz"
[[ $(<"$candidate/REVISION") == "$sha" ]]
[[ -f $candidate/artisan && -f $candidate/vendor/autoload.php && -f $candidate/public/build/manifest.json ]]
[[ -z $(find "$candidate" ! -type f ! -type d -print -quit) ]]
for shared in .env storage bin; do
    [[ ! -e $candidate/$shared ]]
    [[ -e $live/$shared ]]
done
chown -R "root:$account" "$candidate"
chmod -R u=rwX,g=rX,o= "$candidate"
chown "$account:$account" "$candidate/bootstrap/cache"
chmod 0750 "$candidate/bootstrap/cache"
ln -s "$baseline/.env" "$candidate/.env"
ln -s "$baseline/storage" "$candidate/storage"
ln -s "$baseline/bin" "$candidate/bin"
if [[ -L $live/public/storage ]]; then
    ln -s "$baseline/storage/app/public" "$candidate/public/storage"
fi

if ! cmp -s "$candidate/app/Deer/detect.py" "$live/app/Deer/detect.py" &&
    systemctl is-active --quiet plants-deer-detector.service; then
    extra_services+=(plants-deer-detector.service)
fi
if ! cmp -s "$candidate/deploy/mediamtx-live.yml" "$live/deploy/mediamtx-live.yml" &&
    systemctl is-active --quiet plants-camera-live.service; then
    extra_services+=(plants-camera-live.service)
fi

health
printf 'Deploying Plants App revision %s from GitHub run %s.\n' "$sha" "$run_id"
paused=1
systemctl stop "${workers[@]}"
maintenance=1
artisan "$live" down
runuser -u postgres -- pg_dump --format=custom --dbname=plants_app > "$work/database.dump"
mv -T "$work/database.dump" "$state/database-$sha.dump"

switched=1
if [[ ! -L $live ]]; then
    mv -T "$live" "$baseline"
    point_live_at "$baseline"
fi
if [[ -e $release ]]; then
    mv -T "$release" "$work/old-release"
fi
mv -T "$candidate" "$release"
candidate=

# Code rollback keeps applied migrations. Keep schema changes compatible with the previous release.
artisan "$release" migrate --force
point_live_at "$release"
systemctl restart "$php_service"
artisan "$live" up
health
systemctl start "${workers[@]}"
if ((${#extra_services[@]})); then
    systemctl restart "${extra_services[@]}"
fi
complete=1
printf 'Plants App revision %s is live.\n' "$sha"

while IFS= read -r old; do
    if [[ $old != "$release" && $old != "$previous" ]]; then
        rm -rf -- "$old"
    fi
done < <(find "$releases" -regextype posix-extended -maxdepth 1 -type d -regex "$releases/[0-9a-f]{40}")
find "$state" -maxdepth 1 -type f -name 'database-*.dump' -mtime +30 -delete
