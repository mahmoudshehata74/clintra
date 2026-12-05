#!/usr/bin/env bash
set -Eeuo pipefail
# shellcheck source=deploy/host-security.sh
source "$(dirname "$(realpath "$0")")/host-security.sh"

fixture=$(mktemp -d)
mkdir -p "$fixture/iptables" "$fixture/bin"
ssh-keygen -q -t ed25519 -N '' -f "$fixture/id"
public_key=$(cat "$fixture/id.pub")
oracle_options="command=\"echo 'Please login as the user \\\"ubuntu\\\"';exit 142\",no-port-forwarding"
printf '%s %s\n' "$oracle_options" "$public_key" >"$fixture/oracle.keys"
normalize_authorized_keys "$fixture/oracle.keys" >"$fixture/plain.keys"
cmp "$fixture/plain.keys" "$fixture/id.pub"
normalize_authorized_keys "$fixture/plain.keys" plain >/dev/null
if normalize_authorized_keys "$fixture/oracle.keys" plain >/dev/null 2>&1; then exit 1; fi
printf 'command="no key"\n' >"$fixture/invalid.keys"
if normalize_authorized_keys "$fixture/invalid.keys" >/dev/null 2>&1; then exit 1; fi
: >"$fixture/empty.keys"
if normalize_authorized_keys "$fixture/empty.keys" >/dev/null 2>&1; then exit 1; fi

cat >"$fixture/iptables/rules.v4" <<'EOF'
-A INPUT -p tcp --dport 22 -j ACCEPT
-A INPUT -j REJECT
EOF
printf '%s\n' '-A INPUT -j REJECT' >"$fixture/iptables/rules.v6"
cat >"$fixture/bin/ufw" <<'EOF'
#!/usr/bin/env bash
printf 'ufw %s\n' "$*" >>"$FIXTURE_LOG"
if [[ $* == 'status verbose' ]]; then
    cat <<'STATUS'
Status: active
Logging: on (low)
Default: deny (incoming), allow (outgoing), deny (routed)
New profiles: skip

To                         Action      From
--                         ------      ----
22/tcp                     ALLOW IN    Anywhere
80/tcp                     ALLOW IN    Anywhere
443/tcp                    ALLOW IN    Anywhere
22/tcp (v6)                ALLOW IN    Anywhere (v6)
80/tcp (v6)                ALLOW IN    Anywhere (v6)
443/tcp (v6)               ALLOW IN    Anywhere (v6)
STATUS
fi
EOF
cat >"$fixture/bin/systemctl" <<'EOF'
#!/usr/bin/env bash
printf 'systemctl %s\n' "$*" >>"$FIXTURE_LOG"
case $1 in
    cat) exit 0 ;;
    is-active|is-enabled) [[ ! -e $FIXTURE_DISABLED ]] ;;
    disable) : >"$FIXTURE_DISABLED" ;;
esac
EOF
for command in iptables ip6tables; do
    cat >"$fixture/bin/$command" <<'EOF'
#!/usr/bin/env bash
printf '%s %s\n' "${0##*/}" "$*" >>"$FIXTURE_LOG"
EOF
done
chmod 755 "$fixture/bin/"*
export FIXTURE_LOG="$fixture/firewall.log" FIXTURE_DISABLED="$fixture/disabled"
export PATH="$fixture/bin:$PATH"
if ufw_expected_rules "$(ufw status verbose)$(printf '\n8080/tcp ALLOW IN Anywhere')"; then exit 1; fi
configure_firewall "$fixture/iptables"
[[ ! -e $fixture/iptables/rules.v4 && ! -e $fixture/iptables/rules.v6 ]]
[[ $(find "$fixture/iptables" -name 'rules.v4.*.bak' | wc -l) == 1 ]]
[[ $(find "$fixture/iptables" -name 'rules.v6.*.bak' | wc -l) == 1 ]]
awk '
    /ufw allow 22\/tcp/ && !allow { allow = NR }
    /iptables -P INPUT ACCEPT/ && !policy { policy = NR }
    /systemctl disable --now/ && !stop { stop = NR }
    /iptables -F INPUT/ && !flush { flush = NR }
    END { exit !(allow && policy && stop && flush && allow < policy && policy < stop && stop < flush) }
' "$FIXTURE_LOG"
configure_firewall "$fixture/iptables"
[[ $(find "$fixture/iptables" -name 'rules.v4.*.bak' | wc -l) == 1 ]]
[[ $(find "$fixture/iptables" -name 'rules.v6.*.bak' | wc -l) == 1 ]]
echo 'PASS host security fixtures'
