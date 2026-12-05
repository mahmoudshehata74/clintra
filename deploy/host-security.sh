#!/usr/bin/env bash

# Return the text after the first unquoted space in an authorized_keys line.
# Oracle's forced-command option contains spaces and escaped quotes.
key_after_options() {
    local line=$1 quoted=0 escaped=0 char index
    for ((index = 0; index < ${#line}; index++)); do
        char=${line:index:1}
        if (( escaped )); then escaped=0; continue; fi
        if [[ $char == \\ && $quoted == 1 ]]; then escaped=1; continue; fi
        if [[ $char == '"' ]]; then quoted=$((1 - quoted)); continue; fi
        if [[ $char == [[:space:]] && $quoted == 0 ]]; then
            line=${line:index}
            line=${line#"${line%%[![:space:]]*}"}
            printf '%s\n' "$line"
            return 0
        fi
    done
    return 1
}

# Print one plain public key per line. In plain mode, reject any options.
normalize_authorized_keys() {
    local source=$1 mode=${2:-strip} line rest type blob comment key line_number=0 count=0
    [[ -r $source && -f $source && ! -L $source ]] || { echo "Unreadable authorized_keys: $source" >&2; return 1; }
    while IFS= read -r line || [[ -n $line ]]; do
        line_number=$((line_number + 1))
        line=${line%$'\r'}
        line=${line#"${line%%[![:space:]]*}"}
        [[ -z $line || $line == \#* ]] && continue
        rest=$line
        if [[ ! $rest =~ ^(ssh-|ecdsa-|sk-) ]]; then
            if [[ $mode == plain ]] || ! rest=$(key_after_options "$line"); then
                echo "Invalid or option-prefixed key at $source:$line_number" >&2
                return 1
            fi
        fi
        read -r type blob comment <<<"$rest"
        if [[ ! $type =~ ^(ssh-|ecdsa-|sk-) || ! $blob =~ ^[A-Za-z0-9+/]+={0,2}$ ]]; then
            echo "Invalid public key at $source:$line_number" >&2
            return 1
        fi
        key="$type $blob${comment:+ $comment}"
        if ! ssh-keygen -l -f <(printf '%s\n' "$key") >/dev/null 2>&1; then
            echo "ssh-keygen rejected $source:$line_number" >&2
            return 1
        fi
        printf '%s\n' "$key"
        count=$((count + 1))
    done <"$source"
    (( count > 0 )) || { echo "No valid public keys in $source" >&2; return 1; }
}

install_clintra_keys() {
    local source=$1 target=$2 normalized candidate backup stamp
    normalized=$(normalize_authorized_keys "$source") || return 1
    if [[ -f $target ]] && cmp -s "$target" <(printf '%s\n' "$normalized"); then
        return 0
    fi
    candidate=$(mktemp "$target.next.XXXXXX") || return 1
    printf '%s\n' "$normalized" >"$candidate"
    chown clintra:clintra "$candidate"
    chmod 600 "$candidate"
    if [[ -e $target || -L $target ]]; then
        stamp=$(date -u +%Y%m%dT%H%M%SZ)
        backup="$target.$stamp.bak"
        [[ ! -e $backup ]] || { echo "Backup already exists: $backup" >&2; return 1; }
        mv -- "$target" "$backup"
    fi
    mv -- "$candidate" "$target"
}

clintra_key_file_ready() {
    local home=/home/clintra directory keys mode
    directory=$home/.ssh
    keys=$directory/authorized_keys
    [[ -d $home && ! -L $home && $(stat -c %U "$home") == clintra ]] || return 1
    mode=$(stat -c %a "$home") || return 1
    (( (8#$mode & 0022) == 0 )) || return 1
    [[ -d $directory && ! -L $directory && $(stat -c '%U:%G:%a' "$directory") == clintra:clintra:700 ]] || return 1
    [[ -s $keys && -f $keys && ! -L $keys && $(stat -c '%U:%G:%a' "$keys") == clintra:clintra:600 ]] || return 1
    normalize_authorized_keys "$keys" plain >/dev/null
}

# Inspect the effective Match rules for the account before reloading sshd.
clintra_sshd_ready() {
    local settings
    settings=$(sshd -T -C user=clintra,host=localhost,addr=127.0.0.1) || return 1
    for required in 'pubkeyauthentication yes' 'strictmodes yes' 'authenticationmethods any' \
        'passwordauthentication no' 'kbdinteractiveauthentication no' 'permitrootlogin no'; do
        grep -qx "$required" <<<"$settings" || return 1
    done
    awk '$1 == "authorizedkeysfile" { for (i = 2; i <= NF; i++) if ($i == ".ssh/authorized_keys" || $i == "%h/.ssh/authorized_keys") found = 1 } END { exit !found }' <<<"$settings"
}

ufw_expected_rules() {
    local status=$1
    grep -qx 'Status: active' <<<"$status" || return 1
    grep -Eq '^Default: deny \(incoming\), allow \(outgoing\)' <<<"$status" || return 1
    awk '
        /^To[[:space:]]+Action[[:space:]]+From/ { table = 1; next }
        table && /^--/ { next }
        table && NF {
            port = $1
            if (port != "22/tcp" && port != "80/tcp" && port != "443/tcp") bad = 1
            if ($2 == "(v6)") {
                family = "v6"; action = $3; direction = $4; source = $5
                if ($6 != "(v6)" || NF != 6) bad = 1
            } else {
                family = "v4"; action = $2; direction = $3; source = $4
                if (NF != 4) bad = 1
            }
            if (action != "ALLOW" || direction != "IN" || source != "Anywhere") bad = 1
            seen[port "/" family]++
        }
        END {
            if (!table || bad) exit 1
            for (i = 1; i <= 3; i++) {
                port = (i == 1 ? "22/tcp" : i == 2 ? "80/tcp" : "443/tcp")
                if (seen[port "/v4"] != 1 || seen[port "/v6"] > 1) exit 1
            }
        }
    ' <<<"$status"
}

# Keep Oracle's link-local output policy when UFW takes over at boot.
extract_persistent_output_rules() {
    local source=$1
    awk '
        /^\*filter$/ { filter = 1; next }
        /^COMMIT$/ { filter = 0 }
        filter && /^-A OUTPUT[[:space:]]/ {
            sub(/^-A OUTPUT/, "-A ufw-before-output")
            print
            next
        }
        filter && (/^:InstanceServices[[:space:]]/ || /^-A InstanceServices[[:space:]]/) { print }
    ' "$source"
}

persist_persistent_output_rules() {
    local source=$1 before=$2 restore=$3 candidate backup stamp
    local -a output_rules=()
    mapfile -t output_rules < <(extract_persistent_output_rules "$source")
    (( ${#output_rules[@]} > 0 )) || return 0
    [[ -f $before && ! -L $before ]] || { echo "Missing UFW rules file: $before" >&2; return 1; }
    if grep -qx '# BEGIN CLINTRA PERSISTENT OUTPUT' "$before"; then
        cmp -s <(printf '%s\n' "${output_rules[@]}") <(awk '
            /^# BEGIN CLINTRA PERSISTENT OUTPUT$/ { inside = 1; next }
            /^# END CLINTRA PERSISTENT OUTPUT$/ { inside = 0; next }
            inside { print }
        ' "$before") || { echo "Persistent output rules differ in $before" >&2; return 1; }
        return 0
    fi
    if grep -Eq '^(:InstanceServices[[:space:]]|-A OUTPUT[[:space:]]|-A InstanceServices[[:space:]]|-A ufw-before-output .* -j InstanceServices$)' "$before"; then
        echo "UFW already has unmanaged output rules: $before" >&2; return 1
    fi
    candidate=$(mktemp "$before.next.XXXXXX") || return 1
    awk '
        FNR == NR { rules[++count] = $0; next }
        /^\*filter$/ { filter = 1; sections++; print; next }
        filter && !inserted && (/^-A[[:space:]]/ || /^COMMIT$/) {
            print "# BEGIN CLINTRA PERSISTENT OUTPUT"
            for (i = 1; i <= count; i++) print rules[i]
            print "# END CLINTRA PERSISTENT OUTPUT"
            inserted = 1
        }
        /^COMMIT$/ { filter = 0 }
        { print }
        END { if (sections != 1 || !inserted) exit 1 }
    ' <(printf '%s\n' "${output_rules[@]}") "$before" >"$candidate" || return 1
    "$restore" --test <"$candidate" || { echo "Invalid UFW rules: $candidate" >&2; return 1; }
    chmod --reference="$before" "$candidate"
    chown --reference="$before" "$candidate"
    stamp=$(date -u +%Y%m%dT%H%M%SZ)
    backup="$before.$stamp.bak"
    [[ ! -e $backup ]] || { echo "Backup already exists: $backup" >&2; return 1; }
    mv -- "$before" "$backup"
    mv -- "$candidate" "$before"
}

oracle_instance_services_ready() {
    local before=${1:-/etc/ufw/before.rules}
    grep -Eq '^:InstanceServices[[:space:]]' "$before" &&
        grep -Fqx -- '-A ufw-before-output -d 169.254.0.0/16 -j InstanceServices' "$before" &&
        iptables -S InstanceServices >/dev/null 2>&1 &&
        iptables -S ufw-before-output | grep -Eq '^-A ufw-before-output -d 169\.254\.0\.0/16 -j InstanceServices$'
}

configure_firewall() {
    local rules_dir=${1:-/etc/iptables} ufw_dir=${2:-/etc/ufw} marker_dir=${3:-/etc/clintra}
    local unit=0 migrate=0 oracle_chain=0 file stamp backup
    if systemctl cat netfilter-persistent.service >/dev/null 2>&1; then unit=1; fi
    if (( unit )) && { systemctl is-active --quiet netfilter-persistent.service ||
                      systemctl is-enabled --quiet netfilter-persistent.service ||
                      [[ -e $rules_dir/rules.v4 || -e $rules_dir/rules.v6 ]]; }; then
        migrate=1
    fi
    if [[ -f $rules_dir/rules.v4 ]] && grep -Eq -- '-j[[:space:]]+REJECT([[:space:]]|$)' "$rules_dir/rules.v4"; then
        migrate=1
    fi
    if (( migrate )); then
        if ! command -v iptables >/dev/null || ! command -v ip6tables >/dev/null ||
           ! command -v iptables-restore >/dev/null || ! command -v ip6tables-restore >/dev/null; then
            echo 'iptables and iptables-restore are required for firewall migration' >&2; return 1
        fi
        if [[ -f $rules_dir/rules.v4 ]]; then
            if grep -Eq '^-A OUTPUT -d 169\.254\.0\.0/16 -j InstanceServices$' "$rules_dir/rules.v4"; then
                grep -Eq '^:InstanceServices[[:space:]]' "$rules_dir/rules.v4" || {
                    echo 'Oracle OUTPUT jump has no InstanceServices chain' >&2; return 1;
                }
                grep -Eq '^-A InstanceServices[[:space:]]' "$rules_dir/rules.v4" || {
                    echo 'Oracle InstanceServices chain has no rules' >&2; return 1;
                }
                oracle_chain=1
            fi
            persist_persistent_output_rules "$rules_dir/rules.v4" "$ufw_dir/before.rules" iptables-restore
        fi
        if [[ -f $rules_dir/rules.v6 ]]; then
            persist_persistent_output_rules "$rules_dir/rules.v6" "$ufw_dir/before6.rules" ip6tables-restore
        fi
    fi
    # Save outbound policy before any UFW action can reload its rules.
    # Add SSH before changing either manager or the INPUT policy.
    ufw allow 22/tcp
    ufw default deny incoming
    ufw default allow outgoing
    ufw allow 80/tcp
    ufw allow 443/tcp
    if (( migrate )); then
        # An ACCEPT policy keeps SSH reachable if stopping netfilter-persistent
        # removes its explicit port 22 rule before UFW is enabled.
        iptables -P INPUT ACCEPT
        ip6tables -P INPUT ACCEPT
        if (( unit )); then systemctl disable --now netfilter-persistent.service; fi
        stamp=$(date -u +%Y%m%dT%H%M%SZ)
        for file in rules.v4 rules.v6; do
            if [[ -e $rules_dir/$file ]]; then
                backup="$rules_dir/$file.$stamp.bak"
                [[ ! -e $backup ]] || { echo "Backup already exists: $backup" >&2; return 1; }
                mv -- "$rules_dir/$file" "$backup"
            fi
        done
        iptables -F INPUT
        ip6tables -F INPUT
    fi
    ufw --force enable
    ufw reload
    if (( oracle_chain )); then
        oracle_instance_services_ready "$ufw_dir/before.rules" || {
            echo 'Oracle InstanceServices policy is not active after UFW reload' >&2; return 1;
        }
        install -d -m 755 "$marker_dir"
        install -m 600 /dev/null "$marker_dir/.oracle-outbound-migrated"
    fi
    ufw_expected_rules "$(ufw status verbose)" || {
        echo 'UFW must allow exactly TCP 22, 80, and 443' >&2; return 1;
    }
}
