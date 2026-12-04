#!/usr/bin/env bash
set -Eeuo pipefail

CONFIG=/etc/clintra/clintra.conf
# shellcheck disable=SC2034
SECRETS=/etc/clintra/secrets
# shellcheck disable=SC2034
BASE=/srv/clintra

load_config() {
    [[ -r "$CONFIG" ]] || { echo "Missing $CONFIG" >&2; exit 1; }
    # Root-owned operator configuration; never load a user-writable file.
    [[ $(stat -c %u "$CONFIG") == 0 && $(stat -c %a "$CONFIG") =~ ^(600|640|644)$ ]] || {
        echo "Unsafe configuration ownership or mode" >&2; exit 1;
    }
    set -a
    # shellcheck disable=SC1090
    source "$CONFIG"
    set +a
    local name
    for name in DOMAIN APP_HOST API_HOST ADMIN_HOST LETSENCRYPT_EMAIL REPO_URL B2_ENDPOINT B2_REGION B2_BUCKET; do
        [[ -n ${!name:-} ]] || { echo "Missing $name" >&2; exit 1; }
    done
    for name in DOMAIN APP_HOST API_HOST ADMIN_HOST B2_ENDPOINT B2_REGION B2_BUCKET; do
        [[ ${!name} =~ ^[A-Za-z0-9][A-Za-z0-9.-]*$ ]] || { echo "Invalid $name" >&2; exit 1; }
    done
    [[ $APP_HOST == "app.$DOMAIN" && $API_HOST == "api.$DOMAIN" && $ADMIN_HOST == "admin.$DOMAIN" ]] || {
        echo 'Hosts must be app, api, and admin under DOMAIN' >&2; exit 1;
    }
    [[ $B2_ENDPOINT == "s3.$B2_REGION.backblazeb2.com" ]] || {
        echo 'B2_ENDPOINT must match the B2 bucket region' >&2; exit 1;
    }
}

api_cli() {
    local release=$1
    shift
    local runner=()
    if [[ $(id -un) != clintra ]]; then runner=(sudo -u clintra); fi
    # shellcheck disable=SC2016
    "${runner[@]}" env -i PATH=/usr/local/bin:/usr/bin:/bin HOME=/home/clintra \
        APP_CONFIG_CACHE="$release/api/bootstrap/cache/cli.php" \
        APP_ROUTES_CACHE="$release/api/bootstrap/cache/cli-routes.php" \
        VIEW_COMPILED_PATH="$release/api/bootstrap/cache/views-cli" \
        bash -c 'umask 077; set -a; source /etc/clintra/secrets/api-cli.env; set +a; cd "$1/api"; shift; exec php artisan "$@"' bash "$release" "$@"
}

admin_cli() {
    local release=$1
    shift
    local runner=()
    if [[ $(id -un) != clintra ]]; then runner=(sudo -u clintra); fi
    # shellcheck disable=SC2016
    "${runner[@]}" env -i PATH=/usr/local/bin:/usr/bin:/bin HOME=/home/clintra \
        APP_CONFIG_CACHE="$release/admin/bootstrap/cache/cli.php" \
        APP_ROUTES_CACHE="$release/admin/bootstrap/cache/cli-routes.php" \
        VIEW_COMPILED_PATH="$release/admin/bootstrap/cache/views-cli" \
        bash -c 'umask 077; set -a; source /etc/clintra/secrets/admin-cli.env; set +a; cd "$1/admin"; shift; exec php artisan "$@"' bash "$release" "$@"
}

latest_backup_age_hours() {
    sudo -u postgres pgbackrest --stanza=clintra --output=json info |
        python3 -c 'import json,sys,time; x=json.load(sys.stdin); b=x[0].get("backup",[]); print(int((time.time()-max(i["timestamp"]["stop"] for i in b))/3600) if b else 999999)'
}

repo_backup_state() {
    sudo -u postgres pgbackrest --stanza=clintra --output=json info |
        python3 -c 'import json,sys
x=json.load(sys.stdin)
if len(x) != 1 or x[0].get("name") != "clintra": sys.exit("Unexpected pgBackRest stanza response")
s=x[0].get("status", {})
if x[0].get("backup") and s.get("code") == 0: print("backups")
elif s.get("code") == 1 and s.get("message") == "missing stanza path" and not x[0].get("backup"): print("missing")
elif s.get("code") == 2 and s.get("message") == "no valid backups" and not x[0].get("backup"): print("empty")
else: sys.exit("pgBackRest repository is unavailable or inconsistent: " + str(s))'
}
