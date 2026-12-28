#!/usr/bin/env bash
set -Eeuo pipefail
# Applies edited API env files to the running release without a deploy. Run as root.
# Each release caches its config when it is deployed (deploy.sh), so an edit to api-http.env, api-cli.env or
# api-worker.env (the review and message switches, REVIEW_ENABLED=false as the kill switch, a rotated provider
# key) does nothing until the three caches are rebuilt: this rebuilds them, reloads PHP-FPM and restarts the workers.
# deploy.sh cannot do it: the same commit again exits as "Already active".
# shellcheck source=deploy/lib.sh
source "$(dirname "$(realpath "$0")")/lib.sh"
[[ $(id -u) == 0 ]] || { echo 'Run as root' >&2; exit 1; }
[[ $# == 0 ]] || { echo 'Usage: recache.sh' >&2; exit 1; }
load_config
current=$(readlink -f "$BASE/current")
[[ -d $current ]] || { echo 'No active release' >&2; exit 1; }
api_cli "$current" config:cache
chmod 600 "$current/api/bootstrap/cache/cli.php"
api_worker "$current" config:cache
chmod 600 "$current/api/bootstrap/cache/worker.php"
sudo -u clintra bash -c "$(declare -f cache_http_config); cache_http_config \"\$1\" api" bash "$current"
systemctl reload php8.3-fpm
systemctl restart clintra-worker@reviews.service clintra-worker@messages.service
echo "Config re-cached for ${current##*/}; PHP-FPM reloaded, workers restarted"
