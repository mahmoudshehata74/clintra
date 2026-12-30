#!/usr/bin/env bash
set -Eeuo pipefail
# shellcheck source=deploy/lib.sh
source "$(dirname "$(realpath "$0")")/lib.sh"
[[ $(id -un) == clintra ]] || { echo 'Run as clintra' >&2; exit 1; }
load_config
echo "Deployment kit: $(dirname "$(realpath "$0")")"
drill=0
if [[ -e /etc/clintra/.drill ]]; then
    drill=1
    [[ $(sudo -u postgres psql -XAtqc 'SHOW archive_mode') == off ]] || {
        echo 'DRILL PostgreSQL archiving is enabled; refusing deploy' >&2; exit 1;
    }
    echo 'DRILL server — backup commands disabled'
fi

if [[ ${1:-} == --rollback ]]; then
    [[ $# == 1 ]] || { echo 'Usage: deploy.sh --rollback' >&2; exit 1; }
    current=$(readlink -f "$BASE/current")
    if [[ -f $BASE/rollback-completed && $(cat "$BASE/rollback-completed") == "$current" ]]; then
        echo "Already rolled back to $current"
        exit 0
    fi
    previous=$(readlink -f "$BASE/previous")
    [[ -d $current && -d $previous && $current != "$previous" && $previous == "$BASE/releases/"* ]] || {
        echo 'No previous release' >&2; exit 1;
    }
    ln -s "$previous" "$BASE/.current-next"
    mv -Tf "$BASE/.current-next" "$BASE/current"
    ln -sfn "$current" "$BASE/previous"
    sudo systemctl reload php8.3-fpm
    api_cli "$previous" clintra:preflight
    printf '%s\n' "$previous" >"$BASE/rollback-completed"
    exit 0
fi

[[ $# == 1 && -n $1 && $1 != -* ]] || { echo 'Usage: deploy.sh <git-ref>' >&2; exit 1; }
grep -q '^PANEL_TOTP_KEY=' "$SECRETS/admin-cli.env" || {
    echo 'The panel has no PANEL_TOTP_KEY; run "sudo bash deploy/panel-totp-key.sh install" once, then deploy' >&2; exit 1;
}
# The phase 2 and 4 roles must exist before any migration that grants to them.
feature_roles=$(PGPASSWORD=$(cat "$SECRETS/db-owner") psql -XAtq -h 127.0.0.1 -U clintra_owner -d clintra -c \
    "SELECT count(*) FROM pg_roles WHERE rolname IN ('clintra_jobs', 'clintra_forms', 'clintra_links', 'clintra_admin_features', 'clintra_worker')")
[[ -s $SECRETS/db-worker && $feature_roles == 5 ]] || {
    echo 'The phase 2 and 4 database roles are missing; run "sudo bash deploy/feature-roles.sh install" from a checkout of this release once, then deploy' >&2; exit 1;
}
ref=$1
mkdir -p "$BASE/releases"
if [[ $ref =~ ^[0-9a-f]{40}$ ]]; then
    remote_sha=$ref
else
    remote_sha=$(git ls-remote "$REPO_URL" "$ref" | awk 'NR == 1 {print $1}')
fi
[[ -n $remote_sha ]] || { echo "Unknown ref: $ref" >&2; exit 1; }
if [[ -e $BASE/current && $(git -C "$BASE/current" rev-parse HEAD) == "$remote_sha" ]]; then
    echo "Already active: ${remote_sha:0:12}"
    exit 0
fi
work=$(mktemp -d "$BASE/releases/.pending.XXXXXXXX")
switched=0
cleanup() {
    if [[ $switched == 0 && -d $work ]]; then
        echo "Unpublished release remains at $work" >&2
    fi
}
trap cleanup EXIT
git clone --quiet --no-checkout "$REPO_URL" "$work"
git -C "$work" fetch --quiet origin "$ref"
git -C "$work" checkout --quiet --detach FETCH_HEAD
sha=$(git -C "$work" rev-parse --short=12 HEAD)
release="$BASE/releases/$(date -u +%Y%m%dT%H%M%SZ)-$sha"
[[ ! -e $release ]] || { echo "Release exists: $release" >&2; exit 1; }
mv "$work" "$release"
work=$release

for app in api admin; do
    (cd "$release/$app" && composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction && composer check-platform-reqs --no-dev)
done
if node -e 'process.exit(require(process.argv[1]).scripts?.build ? 0 : 1)' "$release/admin/package.json"; then
    (cd "$release/admin" && corepack pnpm install --frozen-lockfile && corepack pnpm build)
fi
(cd "$release/web" && corepack pnpm install --frozen-lockfile && VITE_API_BASE_URL="https://$API_HOST/api" VITE_PUBLIC_LINK_BASE="https://$APP_HOST" corepack pnpm build)

for app in api admin; do
    if [[ -e "$release/$app/storage" ]]; then
        mv "$release/$app/storage" "$release/$app/storage.package"
    fi
    ln -s "$BASE/shared/$app/storage" "$release/$app/storage"
done
ln -s "$SECRETS/api-http.env" "$release/api/.env"
ln -s "$SECRETS/admin-http.env" "$release/admin/.env"
chgrp clintra-api "$release/api/bootstrap/cache"
chgrp clintra-admin "$release/admin/bootstrap/cache"
chmod 2770 "$release/api/bootstrap/cache" "$release/admin/bootstrap/cache"
mkdir -p "$release/api/bootstrap/cache/views-cli"
chmod 700 "$release/api/bootstrap/cache/views-cli"
mkdir -p "$release/admin/bootstrap/cache/views-cli"
chmod 700 "$release/admin/bootstrap/cache/views-cli"
for app in api admin; do
    mkdir -p "$release/$app/bootstrap/cache/views-http"
    chgrp "clintra-$app" "$release/$app/bootstrap/cache/views-http"
    chmod 2770 "$release/$app/bootstrap/cache/views-http"
done

# Cluster settings preflight requires (bootstrap sets them too): applied on
# every deploy so a host bootstrapped earlier does not need a bootstrap rerun.
for setting in log_parameter_max_length log_parameter_max_length_on_error; do
    sudo -u postgres psql -XAtqc "ALTER SYSTEM SET $setting = 0"
done
sudo -u postgres psql -XAtqc 'SELECT pg_reload_conf()' >/dev/null

if [[ $drill == 0 ]]; then sudo -u postgres pgbackrest --stanza=clintra --type=incr backup; fi
api_cli "$release" migrate --database=pgsql_owner --force
api_cli "$release" config:cache
chmod 600 "$release/api/bootstrap/cache/cli.php"
api_cli "$release" route:cache
api_cli "$release" view:cache
api_worker "$release" config:cache
chmod 600 "$release/api/bootstrap/cache/worker.php"
admin_cli "$release" config:cache
chmod 600 "$release/admin/bootstrap/cache/cli.php"
admin_cli "$release" route:cache
admin_cli "$release" view:cache
for app in api admin; do
    user="clintra-$app"
    cache_http_config "$release" "$app"
    sudo -u "$user" env APP_CONFIG_CACHE="$release/$app/bootstrap/cache/http.php" \
        APP_ROUTES_CACHE="$release/$app/bootstrap/cache/http-routes.php" \
        VIEW_COMPILED_PATH="$release/$app/bootstrap/cache/views-http" \
        php "$release/$app/artisan" route:cache
    sudo -u "$user" env APP_CONFIG_CACHE="$release/$app/bootstrap/cache/http.php" \
        APP_ROUTES_CACHE="$release/$app/bootstrap/cache/http-routes.php" \
        VIEW_COMPILED_PATH="$release/$app/bootstrap/cache/views-http" \
        php "$release/$app/artisan" view:cache
done
admin_cli "$release" filament:assets
# A key that does not decrypt the stored admin TOTP seeds would lock every admin out: refuse before the switch.
admin_cli "$release" panel:check-totp-key
if [[ $drill == 0 ]]; then sudo -u postgres pgbackrest --stanza=clintra --type=incr backup; fi

old=$(readlink -f "$BASE/current" 2>/dev/null || true)
ln -s "$release" "$BASE/.current-next"
mv -Tf "$BASE/.current-next" "$BASE/current"
switched=1
if [[ -n $old ]]; then ln -sfn "$old" "$BASE/previous"; fi
sudo systemctl reload php8.3-fpm
sudo systemctl restart clintra-worker@reviews.service clintra-worker@messages.service
api_cli "$release" clintra:preflight
# After the switch, when the live release sends the key with every call: seeds written before N-8 are in clear.
admin_cli "$release" panel:encrypt-totp-seeds
if [[ $drill == 1 ]]; then
    curl --fail --silent --show-error --insecure --noproxy '*' --resolve "$APP_HOST:443:127.0.0.1" "https://$APP_HOST/" >/dev/null
    curl --fail --silent --show-error --insecure --noproxy '*' --resolve "$API_HOST:443:127.0.0.1" "https://$API_HOST/api/health" >/dev/null
    curl --fail --silent --show-error --insecure --noproxy '*' --resolve "$ADMIN_HOST:443:127.0.0.1" "https://$ADMIN_HOST/up" >/dev/null
else
    curl --fail --silent --show-error "https://$APP_HOST/" >/dev/null
    curl --fail --silent --show-error "https://$API_HOST/api/health" >/dev/null
    curl --fail --silent --show-error "https://$ADMIN_HOST/up" >/dev/null
fi
mapfile -t stale < <(find "$BASE/releases" -mindepth 1 -maxdepth 1 -type d ! -name '.pending.*' -printf '%T@ %p\n' | sort -nr | tail -n +6 | cut -d' ' -f2-)
for directory in "${stale[@]}"; do
    [[ $directory != "$release" && $directory != "$old" ]] && rm -rf -- "$directory"
done
echo "Active release: $release"
