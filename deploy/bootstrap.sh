#!/usr/bin/env bash
set -Eeuo pipefail
# shellcheck source=deploy/lib.sh
source "$(dirname "$(realpath "$0")")/lib.sh"
# shellcheck source=deploy/host-security.sh
source "$(dirname "$(realpath "$0")")/host-security.sh"
[[ $EUID == 0 ]] || { echo 'Run as root' >&2; exit 1; }
# shellcheck source=/dev/null
source /etc/os-release
[[ $ID == ubuntu && $VERSION_ID == 24.04 ]] || { echo 'Ubuntu 24.04 required' >&2; exit 1; }
recover=0
drill=0
target_time=
while (( $# )); do
    case $1 in
        --recover) recover=1; shift ;;
        --drill) drill=1; shift ;;
        --target) [[ $# -ge 2 ]] || { echo '--target needs a UTC time' >&2; exit 1; }; target_time=$2; shift 2 ;;
        *) echo "Unknown option: $1" >&2; exit 1 ;;
    esac
done
[[ -z $target_time || $recover == 1 ]] || { echo '--target requires --recover' >&2; exit 1; }
[[ $drill == 0 || $recover == 1 ]] || { echo '--drill requires --recover' >&2; exit 1; }
[[ $drill == 1 || ! -e /etc/clintra/.drill ]] || { echo 'Drill marker present; refusing normal bootstrap or real recovery' >&2; exit 1; }
if [[ -n $target_time ]]; then
    [[ $target_time =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$ ]] || {
        echo '--target must be UTC YYYY-MM-DDTHH:MM:SSZ' >&2; exit 1;
    }
    target_time=$(date -u -d "$target_time" '+%Y-%m-%d %H:%M:%S+00') || exit 1
fi
load_config
kit=$(dirname "$(realpath "$0")")
config_hash=$(sha256sum "$CONFIG" | cut -d' ' -f1)
if [[ -e /etc/clintra/.bootstrapped ]]; then
    [[ $recover == 0 ]] || { echo 'Recovery requires a new server without a bootstrap marker' >&2; exit 1; }
    [[ $(cat /etc/clintra/.bootstrapped) == "$config_hash" ]] || {
        echo 'Configuration changed after bootstrap; review and apply it manually' >&2; exit 1;
    }
    echo 'Bootstrap already complete; no changes made.'
    exit 0
fi
export DEBIAN_FRONTEND=noninteractive
if [[ $(timedatectl show --property=Timezone --value) != Etc/UTC ]]; then
    timedatectl set-timezone UTC
fi
if [[ ! -e /opt/clintra/deploy/lib.sh ]]; then
    install -d -m 755 /opt/clintra/deploy
    cp -a "$kit/." /opt/clintra/deploy/
    find /opt/clintra/deploy -name '*.sh' -exec chmod 755 {} +
fi

if ! id clintra >/dev/null 2>&1; then
    getent group clintra >/dev/null || groupadd clintra
    useradd --create-home --gid clintra --shell /bin/bash clintra
    echo 'Set the clintra sudo password:'
    passwd clintra
fi
for user in clintra-api clintra-admin; do
    getent group "$user" >/dev/null || groupadd --system "$user"
    if ! id "$user" >/dev/null 2>&1; then
        useradd --system --gid "$user" --home-dir /nonexistent --shell /usr/sbin/nologin "$user"
    fi
done
getent group sudo >/dev/null || groupadd sudo
usermod -aG sudo,clintra-api,clintra-admin clintra
install -d -m 700 -o clintra -g clintra /home/clintra/.ssh
key_user=root
if [[ -n ${SUDO_USER:-} && $SUDO_USER != root ]]; then key_user=$SUDO_USER; fi
key_home=$(getent passwd "$key_user" | cut -d: -f6)
[[ -n $key_home && $key_home == /* ]] || { echo "No home directory for $key_user; SSH settings unchanged" >&2; exit 1; }
install_clintra_keys "$key_home/.ssh/authorized_keys" /home/clintra/.ssh/authorized_keys
clintra_key_file_ready || { echo 'clintra authorized_keys or permissions are invalid; SSH settings unchanged' >&2; exit 1; }

apt-get update
packages=(ca-certificates curl gnupg lsb-release openssl gettext-base python3 \
    postgresql-16 postgresql-client-16 php8.3-fpm php8.3-cli php8.3-pgsql \
    php8.3-mbstring php8.3-xml php8.3-curl php8.3-zip php8.3-intl php8.3-bcmath \
    php8.3-gd php8.3-readline nginx pgbackrest composer git sudo ufw unattended-upgrades fail2ban)
if [[ $drill == 0 ]]; then packages+=(certbot python3-certbot-nginx); fi
apt-get install -y "${packages[@]}"
if ! command -v node >/dev/null || [[ $(node --version) != v22.* ]]; then
    curl -fsSL https://deb.nodesource.com/gpgkey/nodesource-repo.gpg.key |
        gpg --dearmor -o /usr/share/keyrings/nodesource.gpg
    printf 'deb [signed-by=/usr/share/keyrings/nodesource.gpg] https://deb.nodesource.com/node_22.x nodistro main\n' \
        >/etc/apt/sources.list.d/nodesource.list
    apt-get update
    apt-get install -y nodejs
fi
corepack enable
package_manager=$(node -e 'const fs=require("fs"); console.log(JSON.parse(fs.readFileSync(process.argv[1])).packageManager)' "$kit/../web/package.json")
[[ $package_manager == pnpm@* ]] || { echo 'web/packageManager must pin pnpm' >&2; exit 1; }
corepack prepare "$package_manager" --activate

install -d -m 755 "$BASE" "$BASE/releases" "$BASE/shared"
install -d -m 750 -o clintra -g clintra-api "$BASE/shared/api" "$BASE/shared/api/storage"
install -d -m 750 -o clintra-admin -g clintra-admin "$BASE/shared/admin" "$BASE/shared/admin/storage"
for app in api admin; do
    if [[ $app == api ]]; then owner=clintra; group=clintra-api; else owner=clintra-admin; group=clintra-admin; fi
    for directory in app framework framework/cache framework/cache/data framework/sessions framework/views logs; do
        install -d -m 2770 -o "$owner" -g "$group" "$BASE/shared/$app/storage/$directory"
    done
done
chown clintra:clintra "$BASE" "$BASE/releases"
install -d -m 755 -o root -g root /etc/clintra
install -d -m 751 -o root -g root "$SECRETS"
if [[ $drill == 1 ]]; then install -m 600 /dev/null /etc/clintra/.drill; fi
install -d -m 750 -o postgres -g postgres /var/log/pgbackrest
install -d -m 750 -o root -g root /var/log/clintra

if [[ ! -d $BASE/source/.git ]]; then
    git clone --quiet "$REPO_URL" "$BASE/source"
    chown -R clintra:clintra "$BASE/source"
fi
for app in api admin; do
    (cd "$BASE/source/$app" && composer check-platform-reqs --lock --no-dev)
done

secret_once() {
    local path=$1 owner=$2 group=$3 mode=$4 value=$5
    if [[ ! -e $path ]]; then
        printf '%s\n' "$value" >"$path"
        chown "$owner:$group" "$path"
        chmod "$mode" "$path"
    fi
}
recover_secret() {
    local path=$1 owner=$2 group=$3 mode=$4 label=$5 pattern=$6 value
    read -r -s -p "$label: " value </dev/tty
    echo
    [[ -n $value && $value =~ $pattern ]] || { echo "Missing or invalid $label" >&2; exit 1; }
    if [[ -e $path ]]; then
        [[ $(cat "$path") == "$value" ]] || { echo "Existing $label differs; refusing recovery" >&2; exit 1; }
    else
        secret_once "$path" "$owner" "$group" "$mode" "$value"
    fi
    unset value
}
if [[ $recover == 1 ]]; then
    if [[ $drill == 1 ]]; then
        b2_id_label='READ-ONLY Backblaze B2 application key ID'
        b2_key_label='READ-ONLY Backblaze B2 application key'
    else
        b2_id_label='Backblaze B2 application key ID'
        b2_key_label='Backblaze B2 application key'
    fi
    recover_secret "$SECRETS/db-owner" root clintra 640 'Offline clintra_owner password' '^[a-fA-F0-9]{64}$'
    recover_secret "$SECRETS/db-app" root clintra 640 'Offline clintra_app password' '^[a-fA-F0-9]{64}$'
    recover_secret "$SECRETS/db-admin" root clintra 640 'Offline clintra_admin_app password' '^[a-fA-F0-9]{64}$'
    recover_secret "$SECRETS/db-worker" root clintra 640 'Offline clintra_worker password' '^[a-fA-F0-9]{64}$'
    recover_secret "$SECRETS/api-key" root clintra 640 'Offline API APP_KEY' '^base64:[A-Za-z0-9+/]{43}=$'
    recover_secret "$SECRETS/admin-key" root clintra 640 'Offline panel APP_KEY' '^base64:[A-Za-z0-9+/]{43}=$'
    # Admin TOTP seeds in the backup are encrypted with it; checked against the restored database below.
    recover_secret "$SECRETS/panel-totp-key" root clintra 640 'Offline PANEL_TOTP_KEY' '^[A-Za-z0-9+/]{43}=$'
    recover_secret "$SECRETS/pgbackrest-pass" root postgres 640 'Offline pgBackRest passphrase' '^[A-Za-z0-9+/=]+$'
    recover_secret "$SECRETS/b2-key-id" root postgres 640 "$b2_id_label" '^[A-Za-z0-9]+$'
    recover_secret "$SECRETS/b2-app-key" root postgres 640 "$b2_key_label" '^[A-Za-z0-9]+$'
else
    secret_once "$SECRETS/db-owner" root clintra 640 "$(openssl rand -hex 32)"
    secret_once "$SECRETS/db-app" root clintra 640 "$(openssl rand -hex 32)"
    secret_once "$SECRETS/db-admin" root clintra 640 "$(openssl rand -hex 32)"
    secret_once "$SECRETS/db-worker" root clintra 640 "$(openssl rand -hex 32)"
    secret_once "$SECRETS/api-key" root clintra 640 "base64:$(openssl rand -base64 32)"
    secret_once "$SECRETS/admin-key" root clintra 640 "base64:$(openssl rand -base64 32)"
    if [[ ! -e $SECRETS/panel-totp-key ]]; then
        totp_key=$(openssl rand -base64 32)
        secret_once "$SECRETS/panel-totp-key" root clintra 640 "$totp_key"
        printf 'Store this PANEL_TOTP_KEY OFFLINE now (with the other offline secrets); recovery and drills need it and admins cannot sign in without it: %s
' "$totp_key"
        unset totp_key
    fi
    if [[ ! -e $SECRETS/pgbackrest-pass ]]; then
        passphrase=$(openssl rand -base64 48)
        secret_once "$SECRETS/pgbackrest-pass" root postgres 640 "$passphrase"
        printf 'Store this pgBackRest passphrase OFFLINE now; losing it makes backups unrecoverable: %s\n' "$passphrase"
        unset passphrase
    fi
fi
if [[ ! -e $SECRETS/b2-key-id ]]; then
    read -r -s -p 'Backblaze B2 application key ID: ' value </dev/tty
    echo
    [[ $value =~ ^[A-Za-z0-9]+$ ]] || { echo 'Invalid B2 key ID' >&2; exit 1; }
    secret_once "$SECRETS/b2-key-id" root postgres 640 "$value"
    unset value
fi
if [[ ! -e $SECRETS/b2-app-key ]]; then
    read -r -s -p 'Backblaze B2 application key: ' value </dev/tty
    echo
    [[ $value =~ ^[A-Za-z0-9]+$ ]] || { echo 'Invalid B2 application key' >&2; exit 1; }
    secret_once "$SECRETS/b2-app-key" root postgres 640 "$value"
    unset value
fi

OWNER_PASSWORD=$(cat "$SECRETS/db-owner")
APP_PASSWORD=$(cat "$SECRETS/db-app")
ADMIN_PASSWORD=$(cat "$SECRETS/db-admin")
WORKER_PASSWORD=$(cat "$SECRETS/db-worker")
API_KEY=$(cat "$SECRETS/api-key")
ADMIN_KEY=$(cat "$SECRETS/admin-key")
PANEL_TOTP_KEY=$(cat "$SECRETS/panel-totp-key")
B2_KEY_ID=$(cat "$SECRETS/b2-key-id")
B2_APP_KEY=$(cat "$SECRETS/b2-app-key")
PGBACKREST_PASSPHRASE=$(cat "$SECRETS/pgbackrest-pass")
export B2_KEY_ID B2_APP_KEY PGBACKREST_PASSPHRASE

write_env_once() {
    local path=$1 group=$2 content=$3
    if [[ ! -e $path ]]; then
        # Created unreadable to others, never world-readable before the chmod.
        (umask 077 && printf '%s\n' "$content" >"$path")
        chown "root:$group" "$path"
        chmod 640 "$path"
    fi
}
api_common="APP_ENV=production
APP_DEBUG=false
APP_KEY=$API_KEY
APP_URL=https://$API_HOST
APP_LOCALE=ar
APP_FALLBACK_LOCALE=en
APP_FAKER_LOCALE=en_US
LOG_CHANNEL=daily
LOG_DAILY_DAYS=14
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=clintra
DB_USERNAME=clintra_app
DB_PASSWORD=$APP_PASSWORD
CORS_ALLOWED_ORIGINS=https://$APP_HOST
TRUSTED_PROXIES=
SCHEDULER_CONFIGURED=true
ISOLATION_PROBE_ENABLED=false
REVIEW_ENABLED=false
REVIEW_PROVIDER=anthropic
REVIEW_MODEL=
MESSAGES_ENABLED=false
MESSAGES_PROVIDER=whatsapp_cloud
MESSAGES_LINK_BASE=https://$APP_HOST
WHATSAPP_GRAPH_VERSION=
WHATSAPP_PHONE_NUMBER_ID=
WHATSAPP_TEMPLATE_CONFIRMATION=
WHATSAPP_TEMPLATE_REMINDER=
WHATSAPP_TEMPLATE_TURN_LINK=
WHATSAPP_TEMPLATE_TURN_NEAR=
WHATSAPP_TEMPLATE_DOCTOR_LATE="
# The webhook (P9) reads Meta's app secret and verify token in the API pool; the owner adds them (deploy/README.md).
write_env_once "$SECRETS/api-http.env" clintra-api "$api_common
LOG_PATH=$BASE/shared/api/storage/logs/http.log
WHATSAPP_APP_SECRET=
WHATSAPP_VERIFY_TOKEN="
write_env_once "$SECRETS/api-cli.env" clintra "$api_common
LOG_PATH=$BASE/shared/api/storage/logs/cli.log
DB_OWNER_USERNAME=clintra_owner
DB_OWNER_PASSWORD=$OWNER_PASSWORD"
# The worker's own: its login (not the API pool's), and the review provider's key, which the owner adds here
# (deploy/README.md).
write_env_once "$SECRETS/api-worker.env" clintra "$(grep -v '^DB_PASSWORD=' <<<"$api_common")
LOG_PATH=$BASE/shared/api/storage/logs/worker.log
DB_WORKER_PASSWORD=$WORKER_PASSWORD
REVIEW_PROVIDER_KEY=
WHATSAPP_TOKEN="
admin_common="APP_ENV=production
APP_DEBUG=false
APP_KEY=$ADMIN_KEY
APP_URL=https://$ADMIN_HOST
CLINIC_APP_URL=https://$APP_HOST
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=clintra
DB_ADMIN_APP_PASSWORD=$ADMIN_PASSWORD
PANEL_TOTP_KEY=$PANEL_TOTP_KEY
DB_SSLMODE=prefer
ADMIN_IP_ALLOWLIST=${ADMIN_IP_ALLOWLIST:-}
ADMIN_TRUSTED_PROXIES=
SESSION_DRIVER=file
CACHE_STORE=file
LOG_CHANNEL=daily
LOG_DAILY_DAYS=14"
write_env_once "$SECRETS/admin-http.env" clintra-admin "$admin_common
LOG_PATH=$BASE/shared/admin/storage/logs/http.log"
write_env_once "$SECRETS/admin-cli.env" clintra "$admin_common
LOG_PATH=$BASE/shared/admin/storage/logs/cli.log"

ram_kb=$(awk '/MemTotal:/ {print $2}' /proc/meminfo)
shared_mb=$((ram_kb / 1024 / 4))
effective_mb=$((ram_kb * 3 / 4096))
work_mb=$((ram_kb / 1024 / 64))
(( shared_mb >= 128 )) || shared_mb=128
(( work_mb >= 4 )) || work_mb=4
if [[ $recover == 0 ]]; then
sudo -u postgres psql -XAtqc "ALTER SYSTEM SET listen_addresses = 'localhost'"
sudo -u postgres psql -XAtqc "ALTER SYSTEM SET password_encryption = 'scram-sha-256'"
# A constraint error's DETAIL ("Failing row contains (...)") prints the whole
# row, hashes included (pin_hash, code_hash, password_hash). Terse drops it.
sudo -u postgres psql -XAtqc "ALTER SYSTEM SET log_error_verbosity = 'terse'"
# Bind parameters (PIN proofs, codes, keys) never reach the log, even if
# statement logging is switched on later; the default logs them in full.
sudo -u postgres psql -XAtqc "ALTER SYSTEM SET log_parameter_max_length = 0"
sudo -u postgres psql -XAtqc "ALTER SYSTEM SET log_parameter_max_length_on_error = 0"
sudo -u postgres psql -XAtqc "ALTER SYSTEM SET shared_buffers = '${shared_mb}MB'"
sudo -u postgres psql -XAtqc "ALTER SYSTEM SET effective_cache_size = '${effective_mb}MB'"
sudo -u postgres psql -XAtqc "ALTER SYSTEM SET work_mem = '${work_mb}MB'"
sudo -u postgres psql -XAtqc "ALTER SYSTEM SET archive_mode = 'on'"
sudo -u postgres psql -XAtqc "ALTER SYSTEM SET archive_command = 'pgbackrest --stanza=clintra archive-push %p'"
sudo -u postgres psql -XAtqc "ALTER SYSTEM SET archive_timeout = '60s'"
awk '
    /^[[:space:]]*(#|$)/ { next }
    $1 ~ /^host/ && ($4 != "127.0.0.1/32" && $4 != "::1/128") { bad=1 }
    $1 ~ /^host/ && $5 != "scram-sha-256" { bad=1 }
    END { exit bad }
' /etc/postgresql/16/main/pg_hba.conf || { echo 'pg_hba.conf must allow only localhost with SCRAM' >&2; exit 1; }
systemctl restart postgresql
if [[ $(sudo -u postgres psql -XAtqc "SELECT 1 FROM pg_database WHERE datname = 'clintra'") != 1 ]]; then
    sudo -u postgres createdb clintra
fi
{
    printf '\\set owner_password %s\n' "$OWNER_PASSWORD"
    printf '\\set app_password %s\n' "$APP_PASSWORD"
    printf '\\set admin_app_password %s\n' "$ADMIN_PASSWORD"
    printf '\\set worker_password %s\n' "$WORKER_PASSWORD"
    # The role scripts send passwords as literals: keep this session out of the server log.
    printf "SET log_statement = 'none';\nSET log_min_duration_statement = -1;\nSET log_min_error_statement = 'panic';\n"
    printf '\\i %s/api/scripts/provision-roles.sql\n' "$BASE/source"
    printf '\\i %s/api/scripts/provision-admin-roles.sql\n' "$BASE/source"
    printf '\\i %s/api/scripts/provision-feature-roles.sql\n' "$BASE/source"
} | sudo -u postgres psql -X -v ON_ERROR_STOP=1 -d clintra >/dev/null
[[ $(sudo -u postgres psql -XAtqc "SELECT count(*) FROM pg_roles WHERE rolname = 'clintra_fixtures'") == 0 ]] || {
    echo 'clintra_fixtures exists; refusing production setup' >&2; exit 1;
}
fi
envsubst <"$kit/backup/pgbackrest.conf.template" >/etc/pgbackrest.conf.tmp
chown root:postgres /etc/pgbackrest.conf.tmp
chmod 640 /etc/pgbackrest.conf.tmp
if [[ ! -e /etc/pgbackrest.conf ]] || ! cmp -s /etc/pgbackrest.conf.tmp /etc/pgbackrest.conf; then
    mv -f /etc/pgbackrest.conf.tmp /etc/pgbackrest.conf
else
    rm /etc/pgbackrest.conf.tmp
fi
repo_state=$(repo_backup_state) || {
    echo 'Cannot inspect B2 repository; refusing bootstrap. For an existing backup use --recover with the original offline secrets.' >&2
    exit 1
}
if [[ $recover == 1 ]]; then
    [[ $repo_state == backups ]] || { echo 'Recovery requires an existing readable B2 backup' >&2; exit 1; }
    if [[ $drill == 0 ]]; then
        read -r -p 'Type exactly "the old server is powered off" to continue: ' confirmation </dev/tty
        [[ $confirmation == 'the old server is powered off' ]] || { echo 'Power-off confirmation did not match; refusing recovery' >&2; exit 1; }
    fi
    data_dir=/var/lib/postgresql/16/main
    [[ $(realpath "$data_dir") == "$data_dir" && -d $data_dir ]] || { echo 'Unexpected PostgreSQL data path' >&2; exit 1; }
    if systemctl is-active --quiet postgresql; then
        [[ $(sudo -u postgres psql -XAtqc "SELECT count(*) FROM pg_database WHERE datname = 'clintra'") == 0 ]] || {
            echo 'Existing clintra database; recovery requires a fresh server' >&2; exit 1;
        }
    fi
    systemctl stop postgresql
    [[ ! -e $data_dir/postmaster.pid ]] || { echo 'PostgreSQL still has a pid file; refusing restore' >&2; exit 1; }
    saved_dir="${data_dir}.pre-recovery-$(date -u +%Y%m%dT%H%M%SZ)"
    [[ ! -e $saved_dir ]] || { echo 'Saved cluster path exists' >&2; exit 1; }
    mv -- "$data_dir" "$saved_dir"
    install -d -m 700 -o postgres -g postgres "$data_dir"
    restore_args=(--stanza=clintra --pg1-path="$data_dir")
    if [[ $drill == 1 ]]; then restore_args+=(--archive-mode=off); fi
    if [[ -n $target_time ]]; then restore_args+=(--type=time --target="$target_time" --target-action=promote); fi
    sudo -u postgres pgbackrest "${restore_args[@]}" restore
    if [[ $drill == 1 ]]; then
        effective_archive_mode=$(sudo -u postgres /usr/lib/postgresql/16/bin/postgres \
            -D "$data_dir" -c config_file=/etc/postgresql/16/main/postgresql.conf -C archive_mode)
        [[ $effective_archive_mode == off ]] || {
            echo 'DRILL restored configuration would enable archiving; refusing to start PostgreSQL' >&2; exit 1;
        }
    fi
    systemctl start postgresql
    if [[ $drill == 1 ]]; then
        [[ $(sudo -u postgres psql -XAtqc 'SHOW archive_mode') == off ]] || {
            echo 'DRILL archive_mode is not off; refusing to continue' >&2; exit 1;
        }
    else
        sudo -u postgres psql -XAtqc "ALTER SYSTEM SET archive_timeout = '60s'"
        sudo -u postgres psql -XAtqc 'SELECT pg_reload_conf()'
        [[ $(sudo -u postgres psql -XAtqc "SELECT setting FROM pg_settings WHERE name = 'archive_timeout'") == 60 ]] || {
            echo 'Recovered PostgreSQL archive_timeout is not 60 seconds' >&2; exit 1;
        }
        sudo -u postgres pgbackrest --stanza=clintra check
    fi
    for role in owner app admin worker; do
        case $role in
            owner) db_role=clintra_owner; db_password=$OWNER_PASSWORD ;;
            app) db_role=clintra_app; db_password=$APP_PASSWORD ;;
            admin) db_role=clintra_admin_app; db_password=$ADMIN_PASSWORD ;;
            worker) db_role=clintra_worker; db_password=$WORKER_PASSWORD ;;
        esac
        PGPASSWORD="$db_password" psql -XAt -h 127.0.0.1 -p 5432 -U "$db_role" -d clintra -c 'SELECT 1' >/dev/null || {
            echo "Offline password for $db_role does not match restored cluster" >&2; exit 1;
        }
    done
    [[ $(sudo -u postgres psql -XAtqc "SELECT count(*) FROM pg_roles WHERE rolname = 'clintra_fixtures'") == 0 ]] || {
        echo 'Restored cluster contains clintra_fixtures' >&2; exit 1;
    }
    check_panel_totp_key
else
    [[ $repo_state != backups ]] || {
        echo 'B2 already contains backups. Normal bootstrap refuses an existing repository; use --recover with the offline secrets.' >&2; exit 1;
    }
    if [[ $repo_state == missing ]]; then sudo -u postgres pgbackrest --stanza=clintra stanza-create; fi
    sudo -u postgres pgbackrest --stanza=clintra --type=full backup
fi

for pool in api admin; do
    target="/etc/php/8.3/fpm/pool.d/clintra-$pool.conf"
    if [[ ! -e $target ]] || ! cmp -s "$kit/php-fpm/clintra-$pool.conf" "$target"; then
        install -m 644 "$kit/php-fpm/clintra-$pool.conf" "$target"
    fi
done
php-fpm8.3 -t
systemctl restart php8.3-fpm

install -m 644 "$kit/nginx/clintra-http.conf" /etc/nginx/conf.d/clintra-http.conf
if [[ ! -e /etc/nginx/sites-available/clintra-bootstrap ]]; then
    printf 'server { listen 80; server_name %s %s %s; root /var/www/html; }\n' "$APP_HOST" "$API_HOST" "$ADMIN_HOST" \
        >/etc/nginx/sites-available/clintra-bootstrap
    ln -s /etc/nginx/sites-available/clintra-bootstrap /etc/nginx/sites-enabled/clintra-bootstrap
fi
nginx -t
systemctl reload nginx
if [[ $drill == 1 ]]; then
    CERT_ROOT=/etc/clintra/drill-tls
    for host in "$APP_HOST" "$API_HOST" "$ADMIN_HOST"; do
        install -d -m 700 "$CERT_ROOT/$host"
        openssl req -x509 -newkey rsa:2048 -nodes -days 30 \
            -subj "/CN=$host" -addext "subjectAltName=DNS:$host" \
            -keyout "$CERT_ROOT/$host/privkey.pem" -out "$CERT_ROOT/$host/fullchain.pem" >/dev/null 2>&1
        chmod 600 "$CERT_ROOT/$host/privkey.pem"
        chmod 644 "$CERT_ROOT/$host/fullchain.pem"
    done
else
    CERT_ROOT=/etc/letsencrypt/live
    for host in "$APP_HOST" "$API_HOST" "$ADMIN_HOST"; do
        if [[ ! -s $CERT_ROOT/$host/fullchain.pem ]]; then
            certbot certonly --nginx --non-interactive --agree-tos -m "$LETSENCRYPT_EMAIL" -d "$host"
        fi
    done
fi
export CERT_ROOT
for host in app api admin; do
    envsubst "\$APP_HOST \$API_HOST \$ADMIN_HOST \$CERT_ROOT" <"$kit/nginx/$host.conf.template" \
        >"/etc/nginx/sites-available/clintra-$host"
    ln -sfn "/etc/nginx/sites-available/clintra-$host" "/etc/nginx/sites-enabled/clintra-$host"
done
if [[ -L /etc/nginx/sites-enabled/clintra-bootstrap ]]; then unlink /etc/nginx/sites-enabled/clintra-bootstrap; fi
if [[ -L /etc/nginx/sites-enabled/default ]]; then unlink /etc/nginx/sites-enabled/default; fi
nginx -t
systemctl reload nginx
if [[ $drill == 0 ]]; then
    install -m 755 "$kit/renew-hook.sh" /etc/letsencrypt/renewal-hooks/deploy/clintra-nginx
    systemctl enable --now certbot.timer
fi

install -m 644 "$kit/fail2ban/sshd.local" /etc/fail2ban/jail.d/clintra-sshd.local
systemctl enable --now fail2ban
configure_firewall /etc/iptables
dpkg-reconfigure -f noninteractive unattended-upgrades
if [[ $(swapon --show --noheadings | wc -l) == 0 ]]; then
    if [[ ! -e /swapfile ]]; then fallocate -l 2G /swapfile; chmod 600 /swapfile; mkswap /swapfile >/dev/null; fi
    swapon /swapfile
    grep -q '^/swapfile ' /etc/fstab || printf '/swapfile none swap sw 0 0\n' >>/etc/fstab
fi
ssh_config=/etc/ssh/sshd_config.d/00-clintra.conf
ssh_backup=
if [[ -e $ssh_config || -L $ssh_config ]]; then
    ssh_backup="$ssh_config.$(date -u +%Y%m%dT%H%M%SZ).bak"
    [[ ! -e $ssh_backup ]] || { echo "Backup already exists: $ssh_backup" >&2; exit 1; }
    mv -- "$ssh_config" "$ssh_backup"
fi
install -m 644 "$kit/ssh/clintra.conf" "$ssh_config"
if ! { sshd -t && clintra_key_file_ready && clintra_sshd_ready; }; then
    mv -- "$ssh_config" "$ssh_config.$(date -u +%Y%m%dT%H%M%SZ).rejected.bak"
    if [[ -n $ssh_backup ]]; then mv -- "$ssh_backup" "$ssh_config"; fi
    echo 'clintra SSH keys, permissions, or effective sshd settings are invalid; SSH service was not reloaded' >&2
    exit 1
fi
printf 'Test a second session before closing this one: ssh clintra@%s\n' "$APP_HOST"
systemctl reload ssh

for unit in "$kit"/systemd/*; do
    if [[ $drill == 1 && $(basename "$unit") =~ ^(clintra-scheduler|pgbackrest-full|pgbackrest-diff|pgbackrest-check|clintra-restore-rehearsal)\. ]]; then
        continue
    fi
    target="/etc/systemd/system/$(basename "$unit")"
    if [[ ! -e $target ]] || ! cmp -s "$unit" "$target"; then install -m 644 "$unit" "$target"; fi
done
systemctl daemon-reload
if [[ $drill == 0 ]]; then
    for timer in clintra-scheduler pgbackrest-full pgbackrest-diff pgbackrest-check clintra-restore-rehearsal; do
        systemctl enable --now "$timer.timer"
    done
fi
# Started by the first deploy, once a release is there to run.
systemctl enable clintra-worker@reviews.service clintra-worker@messages.service
printf '%s\n' "$config_hash" >/etc/clintra/.bootstrapped
chmod 600 /etc/clintra/.bootstrapped
if [[ $drill == 1 ]]; then
    echo 'DRILL server — backups disabled. Deploy the release, then run deploy/selftest.sh.'
else
    echo 'Bootstrap complete. Deploy the first release, then run deploy/selftest.sh.'
fi
