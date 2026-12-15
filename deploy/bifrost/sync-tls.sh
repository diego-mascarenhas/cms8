#!/usr/bin/env bash
# Also sourced by install.sh so both paths validate and render the same configuration.
set -Eeuo pipefail
export PATH=/usr/sbin:/usr/bin:/sbin:/bin LC_ALL=C
umask 077

name=bifrost-forge-tls
script=/usr/local/sbin/$name
unit=/etc/systemd/system/$name
settings=/etc/livekit/bifrost.conf
stream=/etc/nginx/bifrost-stream.conf
marker='# Managed by bifrost-forge-tls'

fail() { printf 'ERROR: %s\n' "$*" >&2; exit 1; }

load_config() {
    local line key value required host octet
    local fields='HOST_NAME PUBLIC_IP RTC_HOST TURN_HOST RTC_DOMAIN_ID TURN_DOMAIN_ID LIVEKIT_VERSION LIVEKIT_ARCH LIVEKIT_SHA256'
    local label='[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?'
    for key in $fields; do unset "$key"; done
    while IFS= read -r line || [[ -n $line ]]; do
        case "$line" in ''|'#'*) continue ;; esac
        key=${line%%=*}
        value=${line#*=}
        [[ $line == *=* && $key =~ ^[A-Z_0-9]+$ && " $fields " == *" $key "* ]] || fail 'Unexpected config entry.'
        [[ -z ${!key:-} && $value =~ ^[a-z0-9.-]+$ ]] || fail "Invalid or duplicate $key."
        printf -v "$key" '%s' "$value"
    done < "$1"
    for required in $fields; do [[ -n ${!required:-} ]] || fail "Missing $required."; done
    [[ $HOST_NAME =~ ^${label}$ ]] || fail 'Invalid short hostname.'
    [[ $PUBLIC_IP =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}$ ]] || fail 'Expected an IPv4 address.'
    for octet in ${PUBLIC_IP//./ }; do
        [[ $octet == 0 || $octet != 0* ]] && (( 10#$octet <= 255 )) || fail 'Invalid IPv4 address.'
    done
    for host in "$RTC_HOST" "$TURN_HOST"; do
        [[ ${#host} -le 253 && $host =~ ^${label}(\.${label})+$ ]] || fail 'Invalid DNS name.'
    done
    [[ $RTC_DOMAIN_ID =~ ^[1-9][0-9]*$ && $TURN_DOMAIN_ID =~ ^[1-9][0-9]*$ ]] || fail 'Invalid domain ID.'
    [[ $RTC_HOST != "$TURN_HOST" && $RTC_DOMAIN_ID != "$TURN_DOMAIN_ID" ]] || fail 'Expected two different Forge domains.'
    [[ $LIVEKIT_VERSION =~ ^[0-9]+\.[0-9]+\.[0-9]+$ && $LIVEKIT_ARCH =~ ^(arm64|amd64)$ &&
        $LIVEKIT_SHA256 =~ ^[0-9a-f]{64}$ ]] || fail 'Invalid LiveKit release.'
    sites=("$RTC_HOST" "$TURN_HOST")
    domains=("$RTC_DOMAIN_ID" "$TURN_DOMAIN_ID")
}

lock_host() {
    [[ $EUID == 0 && $(uname -s) == Linux && $(hostname -s) == "$HOST_NAME" ]] || fail 'Expected root on the configured Linux host.'
    [[ " $(hostname -I) " == *" $PUBLIC_IP "* ]] || fail 'Unexpected public IP.'
    exec 9>/run/lock/bifrost-install.lock
    flock -n 9 || fail 'Another Bifrost operation is in progress.'
}

forge_certificate() {
    local file=$1 domain=$2 cert key
    cert=$(awk '$1=="ssl_certificate" {sub(/;$/, "", $2); print $2}' "$file")
    key=$(awk '$1=="ssl_certificate_key" {sub(/;$/, "", $2); print $2}' "$file")
    [[ $cert =~ ^/etc/nginx/ssl/domains/${domain}/[0-9]+/server\.crt$ && $key == "${cert%.crt}.key" ]] ||
        fail "Check the active Forge certificate and domain ID for $file."
    printf '%s\n' "$cert"
}

fingerprint() { openssl x509 -noout -fingerprint -sha256; }

read_certificates() {
    local i file cert
    for i in 0 1; do
        file=/etc/nginx/sites-enabled/${sites[i]}
        [[ $(stat -Lc '%u:%a' "$file") == 0:644 ]] || fail "Unexpected permissions: $file."
        cert=$(forge_certificate "$file" "${domains[i]}")
        openssl verify -purpose sslserver -verify_hostname "${sites[i]}" -untrusted "$cert" "$cert" >/dev/null
        certs[i]=$cert
        expected[i]=$(fingerprint < "$cert")
    done
    [[ ${expected[0]} != "${expected[1]}" ]] || fail 'Expected separate Forge certificates.'
}

render_stream() {
    local i
    local ports=(8088 5349)
    cat <<EOF
$marker
stream {
    ssl_protocols TLSv1.2 TLSv1.3;
    server {
        listen 443 ssl default_server;
        listen [::]:443 ssl default_server;
        ssl_reject_handshake on;
        return "";
    }
EOF
    for i in 0 1; do
        cat <<EOF
    server {
        listen 443 ssl;
        listen [::]:443 ssl;
        server_name ${sites[i]};
        # ${expected[i]}
        ssl_certificate ${certs[i]};
        ssl_certificate_key ${certs[i]%.crt}.key;
        proxy_protocol on;
        proxy_pass 127.0.0.1:${ports[i]};
        proxy_timeout 1h;
    }
EOF
    done
    echo '}'
}

verify_live() {
    local i actual
    for i in 0 1; do
        actual=$(timeout 5 openssl s_client -connect 127.0.0.1:443 -servername "${sites[i]}" \
            -verify_return_error -verify_hostname "${sites[i]}" </dev/null 2>/dev/null | fingerprint) || return 1
        [[ $actual == "${expected[i]}" ]] || return 1
    done
    curl -fsS --noproxy '*' --max-time 5 --resolve "$RTC_HOST:443:127.0.0.1" "https://$RTC_HOST/" | grep -qx OK
}

reload_and_verify() {
    local attempt
    nginx -t
    systemctl reload nginx
    for attempt in {1..8}; do
        if verify_live; then return 0; fi
        sleep 0.5
    done
    fail 'RTC health or the served TLS fingerprints did not match Forge.'
}

cleanup_sync() {
    set +e
    if [[ -f $work/previous ]]; then
        mv -f "$work/previous" "$stream"
        nginx -t && systemctl reload nginx
    fi
    rm -rf -- "$work"
}

sync_tls() {
    [[ $# == 1 && ( $1 == --check || $1 == --sync ) ]] || fail 'Usage: sync-tls.sh --check | --sync'
    load_config "$settings"
    lock_host
    grep -Fxq "$marker" "$stream" || fail 'Unmanaged stream configuration.'
    work=$(mktemp -d "${stream%/*}/.bifrost-sync.XXXXXXXX")
    trap cleanup_sync EXIT
    read_certificates
    render_stream > "$work/next"
    if cmp -s "$work/next" "$stream"; then
        verify_live || fail 'Active TLS or LiveKit health check failed.'
        echo 'RTC and both Forge certificates OK.'
        return
    fi
    [[ $1 == --sync ]] || fail 'Forge certificates changed. Run --sync.'
    chmod 0644 "$work/next"
    ln "$stream" "$work/previous"
    mv -f "$work/next" "$stream"
    reload_and_verify
    rm "$work/previous"
    echo 'Forge certificates synchronized.'
}

if [[ ${BASH_SOURCE[0]} == "$0" ]]; then sync_tls "$@"; fi
