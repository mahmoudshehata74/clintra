#!/usr/bin/env bash
set -Eeuo pipefail
# shellcheck source=deploy/lib.sh
source "$(dirname "$(realpath "$0")")/lib.sh"
# shellcheck source=deploy/host-security.sh
source "$(dirname "$(realpath "$0")")/host-security.sh"
[[ $EUID == 0 ]] || { echo 'Run as root' >&2; exit 1; }
load_config
failed=0
drill=0
if [[ -e /etc/clintra/.drill ]]; then
    drill=1
    echo 'DRILL server — backups disabled'
fi
check() {
    local label=$1
    shift
    if "$@" >/dev/null 2>&1; then echo "PASS $label"; else echo "FAIL $label"; failed=1; fi
}
for service in postgresql php8.3-fpm nginx fail2ban; do
    check "service $service active" systemctl is-active --quiet "$service"
done
if [[ $drill == 1 ]]; then
    for timer in clintra-scheduler pgbackrest-full pgbackrest-diff pgbackrest-check clintra-restore-rehearsal; do
        if systemctl is-enabled --quiet "$timer.timer" || systemctl is-active --quiet "$timer.timer"; then
            echo "FAIL DRILL timer $timer is enabled or active"; failed=1
        else
            echo "PASS DRILL timer $timer disabled"
        fi
    done
    # shellcheck disable=SC2016
    check 'DRILL PostgreSQL archive_mode off' bash -c '[[ $(sudo -u postgres psql -XAtqc "SHOW archive_mode") == off ]]'
else
    for timer in clintra-scheduler pgbackrest-full pgbackrest-diff pgbackrest-check clintra-restore-rehearsal certbot; do
        check "timer $timer active" systemctl is-active --quiet "$timer.timer"
    done
    # shellcheck disable=SC2016
    check 'PostgreSQL archive_timeout 60 seconds' bash -c \
        '[[ $(sudo -u postgres psql -XAtqc "SELECT setting FROM pg_settings WHERE name = '\''archive_timeout'\''") == 60 ]]'
fi
check 'timer apt-daily-upgrade active' systemctl is-active --quiet apt-daily-upgrade.timer
check 'service clintra-worker@reviews active' systemctl is-active --quiet clintra-worker@reviews.service
check 'worker logs in as clintra_worker with the review job functions' api_worker "$BASE/current" clintra:work reviews --selftest
check 'service clintra-worker@messages active' systemctl is-active --quiet clintra-worker@messages.service
check 'worker logs in as clintra_worker with the message job functions' api_worker "$BASE/current" clintra:work messages --selftest
# shellcheck disable=SC2016
check 'review provider key only in the worker env file' bash -c '! grep -qs "^REVIEW_PROVIDER_KEY=" "$1/api-http.env" "$1/api-cli.env" "$1/admin-http.env" "$1/admin-cli.env"' bash "$SECRETS"
# shellcheck disable=SC2016
check 'WhatsApp token only in the worker env file' bash -c '! grep -qs "^WHATSAPP_TOKEN=" "$1/api-http.env" "$1/api-cli.env" "$1/admin-http.env" "$1/admin-cli.env"' bash "$SECRETS"
# shellcheck disable=SC2016
check 'PostgreSQL error log omits row data' bash -c '[[ $(sudo -u postgres psql -XAtqc "SHOW log_error_verbosity") == terse ]]'
# shellcheck disable=SC2016
check 'PostgreSQL listens on localhost only' bash -c '
    addresses=$(ss -ltn "( sport = :5432 )" | awk "NR>1 {print \$4}")
    [[ -n $addresses ]] && ! grep -Ev "^(127\\.0\\.0\\.1|\\[::1\\]):5432$" <<<"$addresses"
'
check 'ufw permits exactly TCP 22, 80, 443' ufw_expected_rules "$(ufw status verbose)"
check 'netfilter-persistent inactive' bash -c '! systemctl is-active --quiet netfilter-persistent.service'
check 'netfilter-persistent disabled' bash -c '! systemctl is-enabled --quiet netfilter-persistent.service'
if [[ -e /etc/clintra/.oracle-outbound-migrated ]]; then
    check 'Oracle InstanceServices ufw-before-output policy active' oracle_instance_services_ready
fi
check 'clintra authorized_keys plain and valid' clintra_key_file_ready
# shellcheck disable=SC2016
check 'SSH disables passwords and root login' bash -c '
    settings=$(sshd -T)
    grep -qx "passwordauthentication no" <<<"$settings"
    grep -qx "kbdinteractiveauthentication no" <<<"$settings"
    grep -qx "permitrootlogin no" <<<"$settings"
'
for user in clintra-api clintra-admin; do
    for secret in db-owner db-worker b2-key-id b2-app-key pgbackrest-pass panel-totp-key api-cli.env api-worker.env admin-cli.env; do
        # shellcheck disable=SC2016
        check "$user cannot read $secret" bash -c \
            'test -s "$2" && ! sudo -u "$1" head -c 1 "$2" >/dev/null 2>&1' bash "$user" "$SECRETS/$secret"
    done
    # shellcheck disable=SC2016
    check "$user cannot read pgBackRest configuration" bash -c \
        'test -s /etc/pgbackrest.conf && ! sudo -u "$1" head -c 1 /etc/pgbackrest.conf >/dev/null 2>&1' bash "$user"
    # shellcheck disable=SC2016
    check "$user cannot read API CLI cache" bash -c \
        'test -s "$2" && ! sudo -u "$1" head -c 1 "$2" >/dev/null 2>&1' bash "$user" "$BASE/current/api/bootstrap/cache/cli.php"
done
for app in api admin; do
    for process in http cli; do
        if [[ $process == cli ]]; then user=clintra; else user="clintra-$app"; fi
        env_file="$SECRETS/$app-$process.env"
        log_base="$BASE/shared/$app/storage/logs/$process"
        if grep -qxF "LOG_CHANNEL=daily" "$env_file" &&
           grep -qxF "LOG_DAILY_DAYS=14" "$env_file" &&
           grep -qxF "LOG_PATH=$log_base.log" "$env_file"; then
            # shellcheck disable=SC2016
            if sudo -u "$user" bash -c 'umask 077; printf "selftest %s\n" "$(date -u +%FT%TZ)" >> "$1"' bash \
                "$log_base-$(date -u +%F).log"; then
                echo "PASS $app $process log writable"
            else
                echo "FAIL $app $process log writable"; failed=1
            fi
        else
            echo "FAIL $app $process log configuration"; failed=1
        fi
    done
done
if [[ $drill == 1 ]]; then cert_root=/etc/clintra/drill-tls; else cert_root=/etc/letsencrypt/live; fi
for host in "$APP_HOST" "$API_HOST" "$ADMIN_HOST"; do
    check "certificate $host valid over 14 days" openssl x509 -checkend 1209600 -noout -in "$cert_root/$host/fullchain.pem"
done
if [[ $drill == 0 ]]; then
    backup_age=$(latest_backup_age_hours 2>/dev/null || echo 999999)
    check 'last backup under 26 hours' test "$backup_age" -lt 26
    check 'pgBackRest check' sudo -u postgres pgbackrest --stanza=clintra check
fi
# shellcheck disable=SC2016
check 'root disk use under 80 percent' bash -c '[[ $(df --output=pcent / | tail -1 | tr -dc 0-9) -lt 80 ]]'
# shellcheck disable=SC2016
check 'clintra-api cannot read the panel environment (PANEL_TOTP_KEY)' bash -c \
    'test -s "$1" && ! sudo -u clintra-api head -c 1 "$1" >/dev/null 2>&1' bash "$SECRETS/admin-http.env"
check 'API preflight' api_cli "$BASE/current" clintra:preflight
check 'PANEL_TOTP_KEY decrypts every admin TOTP seed' admin_cli "$BASE/current" panel:check-totp-key
exit "$failed"
