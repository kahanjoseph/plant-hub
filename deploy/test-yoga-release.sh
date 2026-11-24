#!/usr/bin/env bash
set -euo pipefail

script=$(dirname "$(realpath "$0")")/yoga-release.sh
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
export PLANTS_DEPLOY_ROOT=$work/yoga STATE_DIRECTORY=$work/state CREDENTIALS_DIRECTORY=$work/credentials
export DEPLOY_FIXTURE=$work
export PATH="$work/commands:$PATH"
live=$PLANTS_DEPLOY_ROOT/opt/plants-app
settings=$PLANTS_DEPLOY_ROOT/etc/plants-app
first=$(printf '%040d' 1)
second=$(printf '%040d' 2)
third=$(printf '%040d' 3)

mkdir -p "$work/commands" "$STATE_DIRECTORY" "$CREDENTIALS_DIRECTORY" "$settings" \
    "$live/storage" "$live/bin" "$live/app/Deer" "$live/deploy" "$live/public"
printf 'token\n' > "$CREDENTIALS_DIRECTORY/github-token"
printf 'https://yoga:8443\n' > "$settings/deploy-health-origin"
printf 'APP_KEY=existing\n' > "$live/.env"
printf 'existing storage\n' > "$live/storage/sentinel"
touch "$live/artisan" "$live/app/Deer/detect.py" "$live/deploy/mediamtx-live.yml"

cat > "$work/commands/curl" <<'SH'
#!/usr/bin/env bash
set -eu
fixture=$DEPLOY_FIXTURE
sha=$(<"$fixture/sha")
case ${!#} in
    *'/runs?branch=main&event=push&per_page=1')
        cat >/dev/null
        jq -n --arg sha "$sha" --arg result "$(<"$fixture/result")" \
            '{workflow_runs: [{id: 42, head_sha: $sha, event: "push", head_branch: "main", conclusion: $result}]}'
        ;;
    *'/artifacts?name='*)
        cat >/dev/null
        digest=$(sha256sum "$fixture/artifact.zip")
        jq -n --arg name "plants-yoga-$sha" --arg digest "sha256:${digest%% *}" \
            '{artifacts: [{id: 84, name: $name, digest: $digest, expired: false}]}'
        ;;
    *'/artifacts/84/zip')
        cat >/dev/null
        cat "$fixture/artifact.zip"
        ;;
    'https://yoga:8443/login')
        live=$PLANTS_DEPLOY_ROOT/opt/plants-app
        [[ ! -f $fixture/unhealthy || ! -f $live/REVISION || $(<"$live/REVISION") != "$sha" ]]
        ;;
    *) exit 2 ;;
esac
SH

cat > "$work/commands/runuser" <<'SH'
#!/usr/bin/env bash
set -eu
shift 3
case $1 in
    tar) exec "$@" ;;
    pg_dump) printf 'database backup\n' ;;
    /usr/bin/php)
        case $3 in
            down) touch "$PLANTS_DEPLOY_ROOT/opt/plants-app/storage/down" ;;
            up) rm -f "$PLANTS_DEPLOY_ROOT/opt/plants-app/storage/down" ;;
            migrate) [[ -f .env && -d bin && -d storage ]]; printf '%s\n' "$(<REVISION)" >> "$DEPLOY_FIXTURE/migrations" ;;
            *) exit 2 ;;
        esac
        ;;
    *) exit 2 ;;
esac
SH

cat > "$work/commands/systemctl" <<'SH'
#!/usr/bin/env bash
printf '%s\n' "$*" >> "$DEPLOY_FIXTURE/services"
SH

printf '#!/usr/bin/env bash\nexit 0\n' > "$work/commands/chown"
printf '#!/usr/bin/env bash\nexec /usr/bin/install "$1" "$2" "$3" "$8"\n' > "$work/commands/install"
chmod +x "$work/commands/"*

make_artifact() {
    printf '%s\n' "$1" > "$work/sha"
    mkdir -p "$work/package/vendor" "$work/package/public/build" "$work/package/bootstrap/cache" \
        "$work/package/app/Deer" "$work/package/deploy"
    touch "$work/package/artisan" "$work/package/vendor/autoload.php" "$work/package/public/build/manifest.json" \
        "$work/package/app/Deer/detect.py" "$work/package/deploy/mediamtx-live.yml"
    cp "$work/sha" "$work/package/REVISION"
    tar -czf "$work/plants-release.tar.gz" -C "$work/package" .
    (cd "$work" && rm -f artifact.zip && python3 -m zipfile -c artifact.zip plants-release.tar.gz)
}

make_artifact "$first"
printf 'failure\n' > "$work/result"
bash "$script"
[[ ! -L $live && ! -e $work/migrations ]]

printf 'success\n' > "$work/result"
bash "$script"
[[ $(<"$live/REVISION") == "$first" && $(<"$live/.env") == APP_KEY=existing ]]
[[ $(<"$live/storage/sentinel") == 'existing storage' && ! -e $live/storage/down ]]
[[ -s $STATE_DIRECTORY/database-$first.dump ]]

make_artifact "$second"
touch "$work/unhealthy"
if bash "$script"; then
    printf 'An unhealthy release should fail.\n' >&2
    exit 1
fi
[[ $(<"$live/REVISION") == "$first" && ! -e $live/storage/down && -e $STATE_DIRECTORY/failed-$second ]]
bash "$script"
[[ $(wc -l < "$work/migrations") -eq 2 ]]

rm "$work/unhealthy"
make_artifact "$third"
bash "$script"
[[ $(<"$live/REVISION") == "$third" && -e $PLANTS_DEPLOY_ROOT/opt/plants-app-releases/$first/REVISION ]]
if grep -q 'magness\|cloudflared\|plants-camera-recorder' "$work/services"; then
    printf 'The deployment touched an unrelated service.\n' >&2
    exit 1
fi
