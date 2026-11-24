#!/usr/bin/env bash
set -euo pipefail
umask 077

rotate=false
if [[ ${1:-} == --rotate-token ]]; then
    rotate=true
    shift
fi

if [[ $(id -u) -ne 0 || $# -ne 1 || $1 != https://* ]]; then
    printf 'Usage: sudo bash deploy/install-yoga-cd.sh [--rotate-token] https://YOGA_LAN_IP:8443\n' >&2
    exit 2
fi

source_dir=$(dirname "$(realpath "$0")")
settings=/etc/plants-app
ca=/var/lib/plants-app/caddy/caddy/pki/authorities/local/root.crt
origin=${1%/}
[[ -f /opt/plants-app/artisan && -d $settings ]]
curl --fail --silent --show-error --max-time 10 --cacert "$ca" "$origin/up" >/dev/null

for required in jq python3 pg_dump runuser flock; do
    command -v "$required" >/dev/null
done

token_file=$(mktemp "$settings/.github-token.XXXXXX")
trap 'rm -f -- "$token_file"' EXIT
if [[ $rotate == false && -s $settings/github-actions-token ]]; then
    cp "$settings/github-actions-token" "$token_file"
else
    printf 'Enter a fine-grained GitHub token for kahanjoseph/plant-hub with Actions read access.\n' >&2
    read -rs github_token
    printf '\n' >&2
    [[ $github_token =~ ^github_pat_[[:alnum:]_]+$ ]] || { printf 'Expected a fine-grained token.\n' >&2; exit 2; }
    printf '%s\n' "$github_token" > "$token_file"
    unset github_token
fi

{
    printf 'Authorization: Bearer '
    cat "$token_file"
} | curl --fail --silent --show-error --max-time 15 --header @- \
    https://api.github.com/repos/kahanjoseph/plant-hub/actions/workflows/tests.yml >/dev/null

install -m 0600 "$token_file" "$settings/github-actions-token"
printf '%s\n' "$origin" > "$settings/deploy-health-origin"
install -m 0755 "$source_dir/yoga-release.sh" /usr/local/sbin/plants-app-deploy
install -m 0644 "$source_dir/systemd/plants-app-deploy.service" "$source_dir/systemd/plants-app-deploy.timer" /etc/systemd/system/
systemctl daemon-reload
systemctl enable --now plants-app-deploy.timer
printf 'Plants App release timer enabled. Follow it with journalctl -u plants-app-deploy.service.\n'
