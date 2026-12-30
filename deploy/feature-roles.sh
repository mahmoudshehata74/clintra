#!/usr/bin/env bash
set -Eeuo pipefail
# The phase 2 and 4 database roles (docs/design-phase-2-4.md, "Database roles"). Run as root.
#   install  once on a host bootstrapped before they existed, from a checkout of the release
#            that brings them: creates the worker's password ($SECRETS/db-worker) when missing,
#            runs api/scripts/provision-feature-roles.sql (idempotent; it changes no existing
#            role or password) and prints a new password once, to store OFFLINE. Then deploy.
# shellcheck source=deploy/lib.sh
source "$(dirname "$(realpath "$0")")/lib.sh"
[[ $(id -u) == 0 ]] || { echo 'Run as root' >&2; exit 1; }
[[ $# == 1 && $1 == install ]] || { echo 'Usage: feature-roles.sh install' >&2; exit 1; }
load_config
script="$(dirname "$(dirname "$(realpath "$0")")")/api/scripts/provision-feature-roles.sql"
[[ -r $script ]] || { echo "Missing $script; run this from a full checkout of the release" >&2; exit 1; }
secret="$SECRETS/db-worker"

created=0
if [[ ! -e $secret ]]; then
    # Created unreadable to others, never world-readable before the chmod.
    (umask 077 && openssl rand -hex 32 >"$secret.next")
    chown root:clintra "$secret.next"
    chmod 640 "$secret.next"
    mv -f "$secret.next" "$secret"
    created=1
fi
[[ $(cat "$secret") =~ ^[a-fA-F0-9]{64}$ ]] || { echo "Invalid $secret" >&2; exit 1; }

# The password reaches psql on stdin, never on a command line; the script keeps
# its statements out of the server log.
{
    printf '\\set worker_password %s\n' "$(cat "$secret")"
    cat "$script"
} | sudo -u postgres psql -X -v ON_ERROR_STOP=1 -d clintra >/dev/null

if [[ $created == 1 ]]; then
    printf 'Store this clintra_worker password OFFLINE now (with the other offline secrets); recovery needs it: %s\n' "$(cat "$secret")"
fi
echo 'The phase 2 and 4 roles are in place. Now deploy.'
