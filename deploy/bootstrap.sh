#!/usr/bin/env bash
set -Eeuo pipefail
# shellcheck source=deploy/lib.sh
source "$(dirname "$(realpath "$0")")/lib.sh"
[[ $EUID == 0 ]] || { echo 'Run as root' >&2; exit 1; }
# shellcheck source=/dev/null
source /etc/os-release
[[ $ID == ubuntu && $VERSION_ID == 24.04 ]] || { echo 'Ubuntu 24.04 required' >&2; exit 1; }
load_config
kit=$(dirname "$(realpath "$0")")
config_hash=$(sha256sum "$CONFIG" | cut -d' ' -f1)
if [[ -e /etc/clintra/.bootstrapped ]]; then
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
if [[ ! -s /home/clintra/.ssh/authorized_keys ]]; then
    [[ -s /root/.ssh/authorized_keys ]] || { echo 'Root authorized_keys is missing or empty; SSH settings unchanged' >&2; exit 1; }
    install -m 600 -o clintra -g clintra /root/.ssh/authorized_keys /home/clintra/.ssh/authorized_keys
fi
[[ -s /home/clintra/.ssh/authorized_keys ]] || { echo 'clintra authorized_keys missing; SSH settings unchanged' >&2; exit 1; }
chown clintra:clintra /home/clintra/.ssh/authorized_keys
chmod 600 /home/clintra/.ssh/authorized_keys

apt-get update
apt-get install -y ca-certificates curl gnupg lsb-release openssl gettext-base python3 \
    postgresql-16 postgresql-client-16 php8.3-fpm php8.3-cli php8.3-pgsql \
    php8.3-mbstring php8.3-xml php8.3-curl php8.3-zip php8.3-intl php8.3-bcmath \
    php8.3-gd php8.3-readline nginx certbot python3-certbot-nginx pgbackrest \
    composer git sudo ufw unattended-upgrades fail2ban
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
secret_once "$SECRETS/db-owner" root clintra 640 "$(openssl rand -hex 32)"
secret_once "$SECRETS/db-app" root clintra 640 "$(openssl rand -hex 32)"
secret_once "$SECRETS/db-admin" root clintra 640 "$(openssl rand -hex 32)"
secret_once "$SECRETS/api-key" root clintra 640 "base64:$(openssl rand -base64 32)"
secret_once "$SECRETS/admin-key" root clintra 640 "base64:$(openssl rand -base64 32)"
if [[ ! -e $SECRETS/pgbackrest-pass ]]; then
    passphrase=$(openssl rand -base64 48)
    secret_once "$SECRETS/pgbackrest-pass" root postgres 640 "$passphrase"
    printf 'Store this pgBackRest passphrase OFFLINE now; losing it makes backups unrecoverable: %s\n' "$passphrase"
    unset passphrase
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
API_KEY=$(cat "$SECRETS/api-key")
ADMIN_KEY=$(cat "$SECRETS/admin-key")
B2_KEY_ID=$(cat "$SECRETS/b2-key-id")
B2_APP_KEY=$(cat "$SECRETS/b2-app-key")
PGBACKREST_PASSPHRASE=$(cat "$SECRETS/pgbackrest-pass")
export B2_KEY_ID B2_APP_KEY PGBACKREST_PASSPHRASE

write_env_once() {
    local path=$1 group=$2 content=$3
    if [[ ! -e $path ]]; then
        printf '%s\n' "$content" >"$path"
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
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=clintra
DB_USERNAME=clintra_app
DB_PASSWORD=$APP_PASSWORD
CORS_ALLOWED_ORIGINS=https://$APP_HOST
TRUSTED_PROXIES=
SCHEDULER_CONFIGURED=true"
write_env_once "$SECRETS/api-http.env" clintra-api "$api_common"
write_env_once "$SECRETS/api-cli.env" clintra "$api_common
DB_OWNER_USERNAME=clintra_owner
DB_OWNER_PASSWORD=$OWNER_PASSWORD"
write_env_once "$SECRETS/admin-http.env" clintra-admin "APP_ENV=production
APP_DEBUG=false
APP_KEY=$ADMIN_KEY
APP_URL=https://$ADMIN_HOST
CLINIC_APP_URL=https://$APP_HOST
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=clintra
DB_ADMIN_APP_PASSWORD=$ADMIN_PASSWORD
DB_SSLMODE=prefer
ADMIN_IP_ALLOWLIST=${ADMIN_IP_ALLOWLIST:-}
ADMIN_TRUSTED_PROXIES=
SESSION_DRIVER=file
CACHE_STORE=file"

ram_kb=$(awk '/MemTotal:/ {print $2}' /proc/meminfo)
shared_mb=$((ram_kb / 1024 / 4))
effective_mb=$((ram_kb * 3 / 4096))
work_mb=$((ram_kb / 1024 / 64))
(( shared_mb >= 128 )) || shared_mb=128
(( work_mb >= 4 )) || work_mb=4
sudo -u postgres psql -XAtqc "ALTER SYSTEM SET listen_addresses = 'localhost'"
sudo -u postgres psql -XAtqc "ALTER SYSTEM SET password_encryption = 'scram-sha-256'"
sudo -u postgres psql -XAtqc "ALTER SYSTEM SET shared_buffers = '${shared_mb}MB'"
sudo -u postgres psql -XAtqc "ALTER SYSTEM SET effective_cache_size = '${effective_mb}MB'"
sudo -u postgres psql -XAtqc "ALTER SYSTEM SET work_mem = '${work_mb}MB'"
sudo -u postgres psql -XAtqc "ALTER SYSTEM SET archive_mode = 'on'"
sudo -u postgres psql -XAtqc "ALTER SYSTEM SET archive_command = 'pgbackrest --stanza=clintra archive-push %p'"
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
    printf '\\i %s/api/scripts/provision-roles.sql\n' "$BASE/source"
    printf '\\i %s/api/scripts/provision-admin-roles.sql\n' "$BASE/source"
} | sudo -u postgres psql -X -v ON_ERROR_STOP=1 -d clintra >/dev/null
[[ $(sudo -u postgres psql -XAtqc "SELECT count(*) FROM pg_roles WHERE rolname = 'clintra_fixtures'") == 0 ]] || {
    echo 'clintra_fixtures exists; refusing production setup' >&2; exit 1;
}
envsubst <"$kit/backup/pgbackrest.conf.template" >/etc/pgbackrest.conf.tmp
chown root:postgres /etc/pgbackrest.conf.tmp
chmod 640 /etc/pgbackrest.conf.tmp
if [[ ! -e /etc/pgbackrest.conf ]] || ! cmp -s /etc/pgbackrest.conf.tmp /etc/pgbackrest.conf; then
    mv -f /etc/pgbackrest.conf.tmp /etc/pgbackrest.conf
else
    rm /etc/pgbackrest.conf.tmp
fi
if ! sudo -u postgres pgbackrest --stanza=clintra info --output=json |
    python3 -c 'import json,sys; x=json.load(sys.stdin); sys.exit(not bool(x and x[0].get("status",{}).get("code") == 0))'; then
    sudo -u postgres pgbackrest --stanza=clintra stanza-create
fi
if ! sudo -u postgres pgbackrest --stanza=clintra info --output=json | python3 -c 'import json,sys; sys.exit(not bool(json.load(sys.stdin)[0].get("backup")))'; then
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

if [[ ! -e /etc/nginx/sites-available/clintra-bootstrap ]]; then
    printf 'server { listen 80; server_name %s %s %s; root /var/www/html; }\n' "$APP_HOST" "$API_HOST" "$ADMIN_HOST" \
        >/etc/nginx/sites-available/clintra-bootstrap
    ln -s /etc/nginx/sites-available/clintra-bootstrap /etc/nginx/sites-enabled/clintra-bootstrap
fi
nginx -t
systemctl reload nginx
for host in "$APP_HOST" "$API_HOST" "$ADMIN_HOST"; do
    if [[ ! -s /etc/letsencrypt/live/$host/fullchain.pem ]]; then
        certbot certonly --nginx --non-interactive --agree-tos -m "$LETSENCRYPT_EMAIL" -d "$host"
    fi
done
for host in app api admin; do
    envsubst "\$APP_HOST \$API_HOST \$ADMIN_HOST" <"$kit/nginx/$host.conf.template" \
        >"/etc/nginx/sites-available/clintra-$host"
    ln -sfn "/etc/nginx/sites-available/clintra-$host" "/etc/nginx/sites-enabled/clintra-$host"
done
if [[ -L /etc/nginx/sites-enabled/clintra-bootstrap ]]; then unlink /etc/nginx/sites-enabled/clintra-bootstrap; fi
if [[ -L /etc/nginx/sites-enabled/default ]]; then unlink /etc/nginx/sites-enabled/default; fi
nginx -t
systemctl reload nginx
install -m 755 "$kit/renew-hook.sh" /etc/letsencrypt/renewal-hooks/deploy/clintra-nginx
systemctl enable --now certbot.timer

install -m 644 "$kit/fail2ban/sshd.local" /etc/fail2ban/jail.d/clintra-sshd.local
systemctl enable --now fail2ban
ufw default deny incoming
ufw default allow outgoing
ufw allow 22/tcp
ufw allow 80/tcp
ufw allow 443/tcp
ufw --force enable
dpkg-reconfigure -f noninteractive unattended-upgrades
if [[ $(swapon --show --noheadings | wc -l) == 0 ]]; then
    if [[ ! -e /swapfile ]]; then fallocate -l 2G /swapfile; chmod 600 /swapfile; mkswap /swapfile >/dev/null; fi
    swapon /swapfile
    grep -q '^/swapfile ' /etc/fstab || printf '/swapfile none swap sw 0 0\n' >>/etc/fstab
fi
install -m 644 "$kit/ssh/clintra.conf" /etc/ssh/sshd_config.d/99-clintra.conf
sshd -t
systemctl reload ssh
echo 'WARNING: test a second SSH session as clintra before closing this one.'

for unit in "$kit"/systemd/*; do
    target="/etc/systemd/system/$(basename "$unit")"
    if [[ ! -e $target ]] || ! cmp -s "$unit" "$target"; then install -m 644 "$unit" "$target"; fi
done
systemctl daemon-reload
for timer in clintra-scheduler pgbackrest-full pgbackrest-diff pgbackrest-check clintra-restore-rehearsal; do
    systemctl enable --now "$timer.timer"
done
printf '%s\n' "$config_hash" >/etc/clintra/.bootstrapped
chmod 600 /etc/clintra/.bootstrapped
echo 'Bootstrap complete. Deploy the first release, then run deploy/selftest.sh.'
