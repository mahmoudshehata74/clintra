#!/usr/bin/env bash
set -Eeuo pipefail
# shellcheck source=deploy/lib.sh
source "$(dirname "$(realpath "$0")")/lib.sh"
[[ $EUID == 0 ]] || { echo 'Run as root' >&2; exit 1; }
load_config
failed=0
check() {
    local label=$1
    shift
    if "$@" >/dev/null 2>&1; then echo "PASS $label"; else echo "FAIL $label"; failed=1; fi
}
for service in postgresql php8.3-fpm nginx fail2ban; do
    check "service $service active" systemctl is-active --quiet "$service"
done
for timer in clintra-scheduler pgbackrest-full pgbackrest-diff pgbackrest-check clintra-restore-rehearsal certbot apt-daily-upgrade; do
    check "timer $timer active" systemctl is-active --quiet "$timer.timer"
done
# shellcheck disable=SC2016
check 'PostgreSQL listens on localhost only' bash -c '
    addresses=$(ss -ltn "( sport = :5432 )" | awk "NR>1 {print \$4}")
    [[ -n $addresses ]] && ! grep -Ev "^(127\\.0\\.0\\.1|\\[::1\\]):5432$" <<<"$addresses"
'
# shellcheck disable=SC2016
check 'ufw permits only SSH and HTTPS/HTTP' bash -c '
    status=$(ufw status verbose)
    grep -q "Status: active" <<<"$status"
    grep -q "Default: deny (incoming)" <<<"$status"
    for port in 22 80 443; do grep -Eq "^$port/tcp[[:space:]]+ALLOW" <<<"$status"; done
    ! grep "ALLOW" <<<"$status" | grep -Ev "^(22|80|443)/tcp[[:space:]]"
'
# shellcheck disable=SC2016
check 'SSH disables passwords and root login' bash -c '
    settings=$(sshd -T)
    grep -qx "passwordauthentication no" <<<"$settings"
    grep -qx "kbdinteractiveauthentication no" <<<"$settings"
    grep -qx "permitrootlogin no" <<<"$settings"
'
for user in clintra-api clintra-admin; do
    for secret in db-owner b2-key-id b2-app-key pgbackrest-pass api-cli.env admin-cli.env; do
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
for host in "$APP_HOST" "$API_HOST" "$ADMIN_HOST"; do
    check "certificate $host valid over 14 days" openssl x509 -checkend 1209600 -noout -in "/etc/letsencrypt/live/$host/fullchain.pem"
done
backup_age=$(latest_backup_age_hours 2>/dev/null || echo 999999)
check 'last backup under 26 hours' test "$backup_age" -lt 26
check 'pgBackRest check' sudo -u postgres pgbackrest --stanza=clintra check
# shellcheck disable=SC2016
check 'root disk use under 80 percent' bash -c '[[ $(df --output=pcent / | tail -1 | tr -dc 0-9) -lt 80 ]]'
check 'API preflight' api_cli "$BASE/current" clintra:preflight
exit "$failed"
