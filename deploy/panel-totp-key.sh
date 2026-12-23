#!/usr/bin/env bash
set -Eeuo pipefail
# PANEL_TOTP_KEY encrypts admin TOTP seeds at rest (N-8). Run as root.
#   install  once on a host bootstrapped before N-8: generates the key, adds it to
#            both panel env files and prints it once to store OFFLINE. Then deploy.
#   rotate   generates a new key, re-encrypts every seed from the current key in
#            one transaction (API CLI, keys on stdin, never argv/env/logs), installs
#            it for the panel and prints it once. Replace the offline copy.
# shellcheck source=deploy/lib.sh
source "$(dirname "$(realpath "$0")")/lib.sh"
[[ $(id -u) == 0 ]] || { echo 'Run as root' >&2; exit 1; }
[[ $# == 1 && $1 =~ ^(install|rotate)$ ]] || { echo 'Usage: panel-totp-key.sh install|rotate' >&2; exit 1; }
load_config
key_file="$SECRETS/panel-totp-key"

set_env_key() {
    local file=$1 key=$2 next
    next=$(mktemp "$file.XXXXXX")
    # Same owner and mode as the original; the key never appears in a command line.
    chown --reference="$file" "$next"
    chmod --reference="$file" "$next"
    grep -v '^PANEL_TOTP_KEY=' "$file" >"$next" || true
    printf 'PANEL_TOTP_KEY=%s\n' "$key" >>"$next"
    mv -f "$next" "$file"
}

install_key() {
    local key=$1
    printf '%s\n' "$key" >"$key_file.next"
    chown root:clintra "$key_file.next"
    chmod 640 "$key_file.next"
    mv -f "$key_file.next" "$key_file"
    set_env_key "$SECRETS/admin-http.env" "$key"
    set_env_key "$SECRETS/admin-cli.env" "$key"
}

new_key=$(openssl rand -base64 32)
if [[ $1 == install ]]; then
    [[ ! -e $key_file ]] || { echo "PANEL_TOTP_KEY already exists ($key_file); use rotate" >&2; exit 1; }
    install_key "$new_key"
    printf 'Store this PANEL_TOTP_KEY OFFLINE now (with the other offline secrets): %s\n' "$new_key"
    echo 'Now deploy: deploy.sh encrypts the existing seeds after switching to the release.'
    exit 0
fi

[[ -s $key_file ]] || { echo "No $key_file; run install first" >&2; exit 1; }
current=$(readlink -f "$BASE/current")
[[ -d $current ]] || { echo 'No active release' >&2; exit 1; }
# The new key is kept on disk before any seed is re-encrypted: if a later step fails, the
# seeds stay readable with $key_file.pending (install it with the same steps as below).
if [[ -e $key_file.pending ]]; then
    echo "$key_file.pending exists from an unfinished rotation; install or remove it first" >&2; exit 1
fi
(umask 077 && printf '%s\n' "$new_key" >"$key_file.pending")
# Admins cannot sign in from here until the panel's config cache holds the new key.
printf '%s\n%s\n' "$(cat "$key_file")" "$new_key" | api_cli "$current" clintra:admin:rotate-totp-key
install_key "$new_key"
rm -f "$key_file.pending"
admin_cli "$current" config:cache
chmod 600 "$current/admin/bootstrap/cache/cli.php"
sudo -u clintra bash -c "$(declare -f cache_http_config); cache_http_config \"\$1\" admin" bash "$current"
systemctl reload php8.3-fpm
admin_cli "$current" panel:check-totp-key
printf 'Store this new PANEL_TOTP_KEY OFFLINE now and destroy the old copy: %s\n' "$new_key"
unset new_key
