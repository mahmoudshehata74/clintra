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

# Refuses a PANEL_TOTP_KEY that does not decrypt every admin TOTP seed in the
# database (recovery and drills: the offline copy must match the backup). The
# key is a psql variable bound as a parameter: never in argv, SQL text or logs.
check_panel_totp_key() {
    local present result encrypted readable
    present=$(sudo -u postgres psql -XAtq -d clintra -c "SELECT to_regprocedure('platform.admin_totp_key_check()') IS NOT NULL")
    if [[ $present != t ]]; then
        echo 'Restored database predates encrypted admin TOTP seeds; PANEL_TOTP_KEY not checked'
        return 0
    fi
    result=$({
        printf '\set totp_key %s\n' "$PANEL_TOTP_KEY"
        printf '%s\n' 'BEGIN;' "SELECT 'set' FROM set_config('clintra.totp_key', \$1, true) \bind :totp_key \g" \
            "SELECT 'check', c->>'encrypted', c->>'readable' FROM platform.admin_totp_key_check() c;" 'COMMIT;'
    } | sudo -u postgres psql -XAtq -F ' ' -v ON_ERROR_STOP=1 -d clintra | awk '$1 == "check" {print $2, $3}')
    read -r encrypted readable <<<"$result"
    [[ -n $encrypted && $encrypted == "$readable" ]] || {
        echo "Offline PANEL_TOTP_KEY does not decrypt the restored admin TOTP seeds (${readable:-0} of ${encrypted:-?})" >&2; exit 1;
    }
    echo "PANEL_TOTP_KEY decrypts all $encrypted admin TOTP seeds"
}

# Rebuilds an app's HTTP config cache for a release (deploy.sh, and the key
# rotation for the panel), readable by the app's PHP-FPM user only.
# The background worker's artisan (clintra:work): its own env file, which alone holds the review provider's key.
api_worker() {
    local release=$1
    shift
    local runner=()
    if [[ $(id -un) != clintra ]]; then runner=(sudo -u clintra); fi
    # shellcheck disable=SC2016
    "${runner[@]}" env -i PATH=/usr/local/bin:/usr/bin:/bin HOME=/home/clintra         APP_CONFIG_CACHE="$release/api/bootstrap/cache/worker.php"         APP_ROUTES_CACHE="$release/api/bootstrap/cache/cli-routes.php"         VIEW_COMPILED_PATH="$release/api/bootstrap/cache/views-cli"         bash -c 'umask 077; set -a; source /etc/clintra/secrets/api-worker.env; set +a; cd "$1/api"; shift; exec php artisan "$@"' bash "$release" "$@"
}

cache_http_config() {
    local release=$1 app=$2
    # shellcheck disable=SC2016
    env -i PATH=/usr/local/bin:/usr/bin:/bin HOME=/home/clintra \
        APP_CONFIG_CACHE="$release/$app/bootstrap/cache/http.php" \
        APP_ROUTES_CACHE="$release/$app/bootstrap/cache/http-routes.php" \
        VIEW_COMPILED_PATH="$release/$app/bootstrap/cache/views-http" \
        bash -c 'umask 077; cd "$1"; exec php artisan config:cache' bash "$release/$app"
    chmod 640 "$release/$app/bootstrap/cache/http.php"
}
