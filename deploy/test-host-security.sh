#!/usr/bin/env bash
set -Eeuo pipefail
# shellcheck source=deploy/host-security.sh
source "$(dirname "$(realpath "$0")")/host-security.sh"

fixture=$(mktemp -d)
mkdir -p "$fixture/iptables" "$fixture/ufw" "$fixture/clintra" "$fixture/bin"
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
*filter
:INPUT ACCEPT [0:0]
:FORWARD ACCEPT [0:0]
:OUTPUT ACCEPT [0:0]
:InstanceServices - [0:0]
-A INPUT -m state --state RELATED,ESTABLISHED -j ACCEPT
-A INPUT -p tcp -m state --state NEW -m tcp --dport 22 -j ACCEPT
-A INPUT -j REJECT --reject-with icmp-host-prohibited
-A FORWARD -j REJECT --reject-with icmp-host-prohibited
-A OUTPUT -d 169.254.0.0/16 -j InstanceServices
-A OUTPUT -d 198.51.100.0/24 -j REJECT
-A InstanceServices -d 169.254.0.2/32 -p tcp -m owner --uid-owner 0 -m tcp --dport 3260 -j ACCEPT
-A InstanceServices -d 169.254.169.254/32 -p tcp -m owner --uid-owner 0 -m tcp --dport 80 -j ACCEPT
-A InstanceServices -d 169.254.0.0/16 -p tcp -j REJECT --reject-with tcp-reset
-A InstanceServices -d 169.254.0.0/16 -p udp -j REJECT --reject-with icmp-port-unreachable
COMMIT
EOF
cat >"$fixture/iptables/rules.v6" <<'EOF'
*filter
:INPUT ACCEPT [0:0]
:OUTPUT ACCEPT [0:0]
:InstanceServices - [0:0]
-A INPUT -j REJECT
-A OUTPUT -d fe80::/10 -j InstanceServices
-A InstanceServices -d fe80::/10 -j REJECT
COMMIT
EOF
for family in before.rules before6.rules; do
    cat >"$fixture/ufw/$family" <<'EOF'
*filter
:ufw-before-input - [0:0]
:ufw-before-output - [0:0]
-A ufw-before-input -i lo -j ACCEPT
-A ufw-before-output -o lo -j ACCEPT
COMMIT
EOF
done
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
if [[ ${0##*/} == iptables && $1 == -S && ${2:-} == ufw-before-output ]]; then
    printf '%s\n' '-A ufw-before-output -d 169.254.0.0/16 -j InstanceServices'
fi
EOF
done
for command in iptables-restore ip6tables-restore; do
    cat >"$fixture/bin/$command" <<'EOF'
#!/usr/bin/env bash
printf '%s %s\n' "${0##*/}" "$*" >>"$FIXTURE_LOG"
cat >/dev/null
EOF
done
chmod 755 "$fixture/bin/"*
export FIXTURE_LOG="$fixture/firewall.log" FIXTURE_DISABLED="$fixture/disabled"
export PATH="$fixture/bin:$PATH"
if ufw_expected_rules "$(ufw status verbose)$(printf '\n8080/tcp ALLOW IN Anywhere')"; then exit 1; fi
configure_firewall "$fixture/iptables" "$fixture/ufw" "$fixture/clintra"
[[ ! -e $fixture/iptables/rules.v4 && ! -e $fixture/iptables/rules.v6 ]]
[[ $(find "$fixture/iptables" -name 'rules.v4.*.bak' | wc -l) == 1 ]]
[[ $(find "$fixture/iptables" -name 'rules.v6.*.bak' | wc -l) == 1 ]]
[[ -f $fixture/clintra/.oracle-outbound-migrated ]]
for family in before.rules before6.rules; do
    [[ $(find "$fixture/ufw" -name "$family.*.bak" | wc -l) == 1 ]]
    grep -Fqx ':InstanceServices - [0:0]' "$fixture/ufw/$family"
    if grep -Eq '^-A INPUT ' "$fixture/ufw/$family"; then exit 1; fi
done
grep -Fqx -- '-A ufw-before-output -d 169.254.0.0/16 -j InstanceServices' "$fixture/ufw/before.rules"
grep -Fqx -- '-A ufw-before-output -d 198.51.100.0/24 -j REJECT' "$fixture/ufw/before.rules"
grep -Fqx -- '-A InstanceServices -d 169.254.0.2/32 -p tcp -m owner --uid-owner 0 -m tcp --dport 3260 -j ACCEPT' "$fixture/ufw/before.rules"
grep -Fqx -- '-A InstanceServices -d 169.254.169.254/32 -p tcp -m owner --uid-owner 0 -m tcp --dport 80 -j ACCEPT' "$fixture/ufw/before.rules"
grep -Fqx -- '-A InstanceServices -d 169.254.0.0/16 -p tcp -j REJECT --reject-with tcp-reset' "$fixture/ufw/before.rules"
grep -Fqx -- '-A InstanceServices -d 169.254.0.0/16 -p udp -j REJECT --reject-with icmp-port-unreachable' "$fixture/ufw/before.rules"
grep -Fqx -- '-A ufw-before-output -d fe80::/10 -j InstanceServices' "$fixture/ufw/before6.rules"
grep -Fqx -- '-A InstanceServices -d fe80::/10 -j REJECT' "$fixture/ufw/before6.rules"
for family in before.rules before6.rules; do
    if grep -Eq '^-A OUTPUT[[:space:]]' "$fixture/ufw/$family"; then exit 1; fi
done
if [[ $(uname -s) == Linux && -x /usr/sbin/iptables-restore && -x /usr/sbin/ip6tables-restore ]]; then
    sudo /usr/sbin/iptables-restore --test "$fixture/ufw/before.rules"
    sudo /usr/sbin/ip6tables-restore --test "$fixture/ufw/before6.rules"
fi
# With noflush, built-in OUTPUT keeps appended rules while UFW rebuilds its own chain.
# Applying the generated file twice must leave one jump in either family.
simulate_ufw_reloads() {
    local rules=$1 line reloads=0 built_in=0 managed=0
    while (( reloads < 2 )); do
        while IFS= read -r line; do
            case $line in
                ':ufw-before-output '*) managed=0 ;;
                '-A OUTPUT '*)
                    if [[ $line == *' -j InstanceServices' ]]; then built_in=$((built_in + 1)); fi ;;
                '-A ufw-before-output '*)
                    if [[ $line == *' -j InstanceServices' ]]; then managed=$((managed + 1)); fi ;;
            esac
        done <"$rules"
        [[ $((built_in + managed)) == 1 ]] || return 1
        reloads=$((reloads + 1))
    done
}
simulate_ufw_reloads "$fixture/ufw/before.rules"
simulate_ufw_reloads "$fixture/ufw/before6.rules"
if grep -Eq '^(iptables|ip6tables) -[FP] (OUTPUT|InstanceServices)' "$FIXTURE_LOG"; then exit 1; fi
awk '
    /ufw allow 22\/tcp/ && !allow { allow = NR }
    /iptables -P INPUT ACCEPT/ && !policy { policy = NR }
    /iptables-restore --test/ && !persist { persist = NR }
    /systemctl disable --now/ && !stop { stop = NR }
    /iptables -F INPUT/ && !flush { flush = NR }
    END { exit !(allow && persist && policy && stop && flush && persist < allow && allow < policy && policy < stop && stop < flush) }
' "$FIXTURE_LOG"
configure_firewall "$fixture/iptables" "$fixture/ufw" "$fixture/clintra"
[[ $(find "$fixture/iptables" -name 'rules.v4.*.bak' | wc -l) == 1 ]]
[[ $(find "$fixture/iptables" -name 'rules.v6.*.bak' | wc -l) == 1 ]]
[[ $(find "$fixture/ufw" -name 'before.rules.*.bak' | wc -l) == 1 ]]
[[ $(find "$fixture/ufw" -name 'before6.rules.*.bak' | wc -l) == 1 ]]
echo 'PASS host security fixtures'
