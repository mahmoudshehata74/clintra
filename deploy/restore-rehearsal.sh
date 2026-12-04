#!/usr/bin/env bash
set -Eeuo pipefail
# shellcheck source=deploy/lib.sh
source "$(dirname "$(realpath "$0")")/lib.sh"
[[ $EUID == 0 ]] || { echo 'Run as root' >&2; exit 1; }
load_config
[[ -d $BASE/current/api ]] || { echo 'Deploy a release first' >&2; exit 1; }
live=$(sudo -u postgres psql -XAtqc 'SHOW data_directory')
live=$(realpath "$live")
scratch_root=/var/lib/postgresql/clintra-rehearsal
scratch="$scratch_root/$(date -u +%Y%m%dT%H%M%SZ)-$$"
scratch_port=5499
[[ $scratch == "$scratch_root/"* && $scratch != "$live" && $scratch_port != 5432 ]] || exit 1
[[ ! -e $scratch ]] || { echo 'Scratch path already exists' >&2; exit 1; }
if grep -q ':5499' < <(ss -ltn '( sport = :5499 )'); then echo 'Port 5499 is busy' >&2; exit 1; fi
install -d -m 750 -o postgres -g postgres "$scratch_root"
log=/var/log/clintra/restore-rehearsal.log
label=unknown
result=FAIL
started=0
cleanup() {
    local stopped=1
    if [[ $started == 1 ]]; then
        sudo -u postgres /usr/lib/postgresql/16/bin/pg_ctl -D "$scratch" -m immediate stop >/dev/null || stopped=0
    fi
    if [[ $stopped == 1 && -d $scratch && $scratch == "$scratch_root/"* && $scratch != "$live" ]]; then
        rm -rf -- "$scratch"
    fi
    if [[ $stopped == 0 ]]; then echo "Scratch cluster still running at $scratch" >&2; result=FAIL; fi
    printf '%s backup=%s %s\n' "$(date -u +%FT%TZ)" "$label" "$result" >>"$log"
}
trap cleanup EXIT
label=$(sudo -u postgres pgbackrest --stanza=clintra --output=json info |
    python3 -c 'import json,sys; x=json.load(sys.stdin)[0]["backup"]; print(max(x,key=lambda i:i["timestamp"]["stop"])["label"] if x else "none")')
required=$(du -sb "$live" | awk '{print $1}')
available=$(df -B1 --output=avail "$scratch_root" | tail -1 | tr -d ' ')
(( available > required * 2 )) || { echo 'Insufficient free disk for scratch restore' >&2; exit 1; }
install -d -m 700 -o postgres -g postgres "$scratch"
sudo -u postgres pgbackrest --stanza=clintra --pg1-path="$scratch" --archive-mode=off restore
started=1
sudo -u postgres /usr/lib/postgresql/16/bin/pg_ctl -D "$scratch" \
    -o "-c config_file=/etc/postgresql/16/main/postgresql.conf -c data_directory=$scratch -c hba_file=/etc/postgresql/16/main/pg_hba.conf -c port=5499 -c listen_addresses=127.0.0.1 -c archive_mode=off -c archive_command=/bin/true" \
    -l "$scratch/start.log" start
[[ $(sudo -u postgres psql -XAt -p 5499 -c 'SHOW archive_mode') == off ]] || exit 1
sudo -u clintra bash -c '
    set -Eeuo pipefail
    set -a
    source /etc/clintra/secrets/api-cli.env
    set +a
    export DB_PORT=5499 APP_CONFIG_CACHE=/tmp/clintra-rehearsal-uncached-$$.php
    cd /srv/clintra/current/api
    php artisan clintra:preflight
'
for table in organizations patients visits payments; do
    live_count=$(sudo -u postgres psql -XAt -d clintra -c "SELECT count(*) FROM $table")
    restored_count=$(sudo -u postgres psql -XAt -p 5499 -d clintra -c "SELECT count(*) FROM $table")
    [[ $restored_count =~ ^[0-9]+$ && $live_count =~ ^[0-9]+$ ]] || exit 1
    (( restored_count <= live_count )) || { echo "$table count exceeds live" >&2; exit 1; }
    if (( live_count > 0 )); then (( restored_count > 0 )) || { echo "$table missing restored rows" >&2; exit 1; }; fi
    echo "PASS $table rows restored=$restored_count live=$live_count"
done
app_password=$(cat "$SECRETS/db-app")
tenant_rows=$(PGPASSWORD="$app_password" psql -XAt -h 127.0.0.1 -p 5499 -U clintra_app -d clintra \
    -c 'SELECT count(*) FROM organizations')
[[ $tenant_rows == 0 ]] || { echo 'Tenant isolation failed in scratch cluster' >&2; exit 1; }
echo 'PASS tenant isolation without membership'
result=PASS
