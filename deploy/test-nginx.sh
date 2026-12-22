#!/usr/bin/env bash
# Runs the three site templates in a real nginx, unprivileged: rendered as
# bootstrap.sh renders them, then moved to high ports, a fixture release
# directory and fixture FastCGI sockets. Nothing listens on the sockets, so a
# request that reaches PHP answers 502 and one refused by nginx answers 404:
# that difference is what the PHP checks below rely on.
set -Eeuo pipefail
kit=$(dirname "$(realpath "$0")")
fixture=$(mktemp -d)
nginx_pid=
cleanup() {
    if [[ -n $nginx_pid ]]; then kill "$nginx_pid" 2>/dev/null || true; fi
    rm -rf "$fixture"
}
trap cleanup EXIT

export APP_HOST=app.clintra.test API_HOST=api.clintra.test ADMIN_HOST=admin.clintra.test CERT_ROOT=$fixture/certs
mkdir -p "$fixture/sites" "$fixture/tmp" "$fixture/release/api/public" "$fixture/release/admin/public" "$fixture/release/web/dist"
for host in "$APP_HOST" "$API_HOST" "$ADMIN_HOST"; do
    mkdir -p "$CERT_ROOT/$host"
    openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj "/CN=$host" \
        -keyout "$CERT_ROOT/$host/privkey.pem" -out "$CERT_ROOT/$host/fullchain.pem" >/dev/null 2>&1
done
echo '<?php' >"$fixture/release/api/public/index.php"
echo '<?php' >"$fixture/release/api/public/other.php"
echo '<?php' >"$fixture/release/admin/public/index.php"
echo '<?php' >"$fixture/release/admin/public/other.php"
echo '<!doctype html><title>app</title>' >"$fixture/release/web/dist/index.html"
echo 'secret' >"$fixture/release/api/public/.env"

for host in app api admin; do
    envsubst "\$APP_HOST \$API_HOST \$ADMIN_HOST \$CERT_ROOT" <"$kit/nginx/$host.conf.template" |
        sed -e 's/listen 80;/listen 127.0.0.1:18080;/' -e 's/listen 443 ssl;/listen 127.0.0.1:18443 ssl;/' \
            -e '/listen \[::\]/d' -e "s#/srv/clintra/current#$fixture/release#" -e "s#unix:/run/php/#unix:$fixture/#" \
            >"$fixture/sites/$host.conf"
done
cp /etc/nginx/mime.types /etc/nginx/fastcgi_params "$fixture/"
cat >"$fixture/nginx.conf" <<EOF
daemon off;
pid $fixture/nginx.pid;
error_log $fixture/error.log;
events {}
http {
    include mime.types;
    access_log off;
    client_body_temp_path $fixture/tmp/body;
    proxy_temp_path $fixture/tmp/proxy;
    fastcgi_temp_path $fixture/tmp/fastcgi;
    uwsgi_temp_path $fixture/tmp/uwsgi;
    scgi_temp_path $fixture/tmp/scgi;
    include $kit/nginx/clintra-http.conf;
    include $fixture/sites/*.conf;
}
EOF
nginx -t -q -p "$fixture" -e "$fixture/error.log" -c "$fixture/nginx.conf"
nginx -p "$fixture" -e "$fixture/error.log" -c "$fixture/nginx.conf" &
nginx_pid=$!
for _ in $(seq 1 50); do
    if curl -s -o /dev/null "http://127.0.0.1:18080/"; then break; fi
    sleep 0.1
done

failures=0
# expect <host> <path> <status> [<header regex> ...]: one HTTPS request, its status and headers.
expect() {
    local host=$1 path=$2 status=$3 headers actual pattern
    shift 3
    headers=$(curl -sk -D - -o "$fixture/body" --resolve "$host:18443:127.0.0.1" "https://$host:18443$path" | tr -d '\r')
    actual=$(printf '%s\n' "$headers" | sed -n '1s/^HTTP\/[0-9.]* \([0-9]*\).*/\1/p')
    if [[ $actual != "$status" ]]; then
        echo "FAIL $host$path: status $actual, expected $status"
        failures=$((failures + 1))
    fi
    if ! printf '%s\n' "$headers" | grep -qix 'server: nginx'; then
        echo "FAIL $host$path: Server header names a version or is missing"
        failures=$((failures + 1))
    fi
    if grep -q 'nginx/[0-9]' "$fixture/body"; then
        echo "FAIL $host$path: the body names the nginx version"
        failures=$((failures + 1))
    fi
    for pattern in "$@"; do
        if ! printf '%s\n' "$headers" | grep -qiE "$pattern"; then
            echo "FAIL $host$path: no header matching $pattern"
            failures=$((failures + 1))
        fi
    done
}

for host in "$API_HOST" "$ADMIN_HOST"; do
    expect "$host" /index.php 502
    expect "$host" /api/health 502
    expect "$host" '/route?x=1' 502
    expect "$host" /index.php/extra 502
    expect "$host" /other.php 404
    expect "$host" /missing.php 404
    expect "$host" /sub/index.php 404
    expect "$host" /.env 403
    expect "$host" /.env.php 403
done
expect "$API_HOST" /api/health 502 "^content-security-policy: default-src 'none'" '^strict-transport-security: max-age='
expect "$ADMIN_HOST" /panel/sign-in 502 '^referrer-policy: no-referrer' '^strict-transport-security: max-age='
expect "$APP_HOST" / 200 "^content-security-policy: default-src 'self'; script-src 'self';" '^x-frame-options: DENY'
expect "$APP_HOST" /day/today 200 "^content-security-policy: default-src 'self'"
expect "$APP_HOST" /assets/missing.js 404

redirect=$(curl -s -D - -o "$fixture/body" -H "Host: $API_HOST" http://127.0.0.1:18080/x | tr -d '\r')
if ! printf '%s\n' "$redirect" | grep -qix 'server: nginx' || grep -q 'nginx/[0-9]' "$fixture/body"; then
    echo "FAIL http redirect names the nginx version"
    failures=$((failures + 1))
fi

if ((failures > 0)); then
    echo "$failures nginx check(s) failed"
    exit 1
fi
echo "nginx templates: all checks passed"
