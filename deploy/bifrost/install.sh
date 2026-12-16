#!/usr/bin/env bash
# Fresh, dedicated Forge host only. Forge must already have issued both certificates.
set -Eeuo pipefail
here=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
source "$here/sync-tls.sh"

main=/etc/nginx/nginx.conf
http=/etc/nginx/bifrost-http.conf
binary=/usr/local/bin/livekit-server
config=/etc/livekit/bifrost.yaml
keys=/etc/livekit/keys.yaml
program=/etc/supervisor/conf.d/bifrost-livekit.conf

render_main() {
    # Keep Forge's generated HTTPS files intact for renewals, but load neither in http{}.
    awk -v http="$2" -v stream="$3" '
        /^[[:space:]]*include[[:space:]]+\/etc\/nginx\/sites-enabled\/\*;[[:space:]]*$/ {
            print "    include " http ";"; n++; next
        }
        { print }
        END { if (n != 1) exit 1; print "include " stream ";" }
    ' "$1" || fail 'Expected exactly one Forge sites-enabled wildcard.'
}

render_files() {
    render_stream > "$work/stream"
    cat > "$work/http" <<EOF
# Dedicated server: certificate validation is DNS-01. Do not expose site roots.
server {
    listen 80 default_server;
    listen [::]:80 default_server;
    server_name _;
    return 404;
}
log_format bifrost '\$remote_addr [\$time_local] "\$request_method \$uri" \$status \$body_bytes_sent';
map \$http_upgrade \$bifrost_connection { default upgrade; '' close; }
server {
    listen 127.0.0.1:8088 proxy_protocol;
    server_name $RTC_HOST;
    set_real_ip_from 127.0.0.1;
    real_ip_header proxy_protocol;
    access_log /var/log/nginx/bifrost-access.log bifrost;
    error_log /var/log/nginx/bifrost-error.log crit;
    location / {
        proxy_pass http://127.0.0.1:7880;
        proxy_http_version 1.1;
        proxy_set_header Host \$host;
        proxy_set_header Upgrade \$http_upgrade;
        proxy_set_header Connection \$bifrost_connection;
        proxy_set_header X-Forwarded-Proto https;
        proxy_set_header X-Forwarded-For \$remote_addr;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_read_timeout 1h;
        proxy_send_timeout 1h;
        proxy_buffering off;
    }
}
EOF
    cat > "$work/livekit.yaml" <<EOF
port: 7880
bind_addresses: ["127.0.0.1"]
key_file: $keys
rtc:
  node_ip: $PUBLIC_IP
  use_external_ip: false
  tcp_port: 7881
  udp_port: 7882-7885
turn:
  enabled: true
  domain: $TURN_HOST
  udp_port: 3478
  tls_port: 5349
  external_tls: true
  proxy_protocol: true
  proxy_protocol_trusted_cidrs: ["127.0.0.1/32"]
EOF
    cat > "$work/supervisor.conf" <<EOF
[program:bifrost-livekit]
command=$binary --config $config
directory=/etc/livekit
user=livekit
autostart=true
autorestart=true
startsecs=2
stopsignal=SIGTERM
stopwaitsecs=60
redirect_stderr=true
stdout_logfile=/var/log/supervisor/bifrost-livekit.log
stdout_logfile_maxbytes=10MB
stdout_logfile_backups=3
EOF
    cat > "$work/$name.service" <<EOF
[Unit]
Description=Synchronize Bifrost certificates with Forge
After=nginx.service

[Service]
Type=oneshot
ExecStart=/usr/bin/bash $script --sync
EOF
    cat > "$work/$name.timer" <<'EOF'
[Unit]
Description=Check Forge certificate renewals

[Timer]
OnActiveSec=5min
OnUnitInactiveSec=15min

[Install]
WantedBy=timers.target
EOF
}

check_host() {
    local site path arch port
    local enabled=(/etc/nginx/sites-enabled/*)
    case "$(uname -m)" in
        aarch64) arch=arm64 ;;
        x86_64) arch=amd64 ;;
        *) fail 'Unsupported CPU architecture.' ;;
    esac
    [[ $arch == "$LIVEKIT_ARCH" ]] || fail 'LiveKit archive architecture does not match this host.'
    [[ ${#enabled[@]} == 3 && -f /etc/nginx/sites-enabled/000-catch-all ]] || fail 'Expected only Forge default, RTC and TURN sites.'
    for site in "${sites[@]}"; do
        [[ -f /etc/nginx/sites-enabled/$site ]] || fail "Missing Forge site: $site."
        [[ $(getent ahostsv4 "$site" | awk '{print $1}' | sort -u) == "$PUBLIC_IP" ]] || fail "Check DNS for $site."
    done
    for path in "${targets[@]}" /etc/nginx/conf.d/bifrost-http.conf /etc/livekit; do
        [[ ! -e $path && ! -L $path ]] || fail "Already configured: $path. Do not reinstall."
    done
    if id livekit >/dev/null 2>&1; then fail 'Expected a fresh host without a livekit account.'; fi
    systemctl is-active --quiet supervisor
    systemctl is-active --quiet nginx
    nginx -T > "$work/current"
    if grep -Eq '^[[:space:]]*stream[[:space:]]*\{' "$work/current"; then fail 'Another stream proxy exists.'; fi
    ufw status verbose > "$work/firewall"
    grep -q '^Status: active' "$work/firewall" && grep -q 'deny (incoming)' "$work/firewall" ||
        fail 'Expected an active firewall with default deny for incoming traffic.'
    for port in 443/tcp 7881/tcp 7882:7885/udp 3478/udp; do
        grep -Eq "^($port|${port%/*})[[:space:]]+ALLOW IN[[:space:]]+Anywhere([[:space:]]|$)" "$work/firewall" ||
            fail "Check the Forge firewall rule for $port."
    done
}

preflight() {
    local archive=livekit_${LIVEKIT_VERSION}_linux_${LIVEKIT_ARCH}.tar.gz
    check_host
    sha256sum "$main" /etc/nginx/sites-enabled/* > "$work/baseline"
    read_certificates
    render_files
    cp "$here/$archive" "$work/livekit.tar.gz"
    printf '%s  %s\n' "$LIVEKIT_SHA256" "$work/livekit.tar.gz" | sha256sum --check --status || fail 'LiveKit checksum mismatch.'
    tar -xzf "$work/livekit.tar.gz" -C "$work" livekit-server
    "$work/livekit-server" --version
    openssl rand -hex 32 | awk '{print "test: " $1}' > "$work/check.keys"
    sed "s|$keys|$work/check.keys|" "$work/livekit.yaml" > "$work/check.yaml"
    "$work/livekit-server" --config "$work/check.yaml" ports
    systemd-analyze verify "$work/$name.service" "$work/$name.timer"
    # Keep the candidate beside nginx.conf so relative includes resolve exactly as in production.
    render_main "$main" "$work/http" "$work/stream" > "$candidate"
    nginx -T -c "$candidate" > "$work/rendered"
    if grep -Fq '# configuration file /etc/nginx/sites-enabled/' "$work/rendered"; then fail 'Forge listeners still included.'; fi
    [[ $(grep -Ec '^[[:space:]]*listen[[:space:]]+([^ ]*:)?443([ ;]|$)' "$work/rendered") == 6 ]] ||
        fail 'Unexpected 443 listeners.'
    render_main "$main" "$http" "$stream" > "$candidate"
    chmod 0644 "$candidate"
}

cleanup_install() {
    set +e
    if $rollback; then
        echo "Installation failed. Restoring Nginx from $backup." >&2
        if [[ -f $unit.timer ]]; then systemctl disable --now "$name.timer"; fi
        if $switched; then
            cp -p "$backup/nginx.conf" "$main" && nginx -t && systemctl reload nginx ||
                { echo 'Restore failed; keeping all files for manual recovery.' >&2; return 1; }
        fi
        if [[ -f $program ]]; then supervisorctl stop bifrost-livekit; fi
        rm -f -- "${targets[@]}"
        supervisorctl reread
        supervisorctl update bifrost-livekit
        systemctl daemon-reload
        rmdir /etc/livekit
        userdel livekit
    fi
    rm -f -- "$candidate"
    rm -rf -- "$work"
}

install_host() {
    local api_key api_secret
    backup=$(mktemp -d /root/bifrost-nginx.XXXXXXXX)
    cp -p "$main" "$backup/nginx.conf"
    echo "Nginx backup: $backup"
    sha256sum --check --quiet "$work/baseline"
    useradd --system --user-group --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin livekit
    rollback=true
    install -d -m 0750 -o root -g livekit /etc/livekit
    api_key=$(openssl rand -hex 10)
    api_secret=$(openssl rand -hex 32)
    printf 'LK%s: %s\n' "$api_key" "$api_secret" > "$work/keys.yaml"
    unset api_key api_secret
    install -m 0640 -o root -g livekit "$work/keys.yaml" "$keys"
    install -m 0640 -o root -g livekit "$work/livekit.yaml" "$config"
    install -m 0600 "$work/settings" "$settings"
    install -m 0755 "$work/livekit-server" "$binary"
    install -m 0644 "$work/supervisor.conf" "$program"
    supervisorctl reread
    supervisorctl update bifrost-livekit
    curl -fsS --noproxy '*' --retry 5 --retry-connrefused --retry-delay 1 --max-time 4 http://127.0.0.1:7880/ | grep -qx OK
    install -m 0644 "$work/http" "$http"
    install -m 0644 "$work/stream" "$stream"
    sha256sum --check --quiet "$work/baseline"
    switched=true
    mv -f "$candidate" "$main"
    reload_and_verify
    install -m 0755 "$here/sync-tls.sh" "$script"
    install -m 0644 "$work/$name.service" "$unit.service"
    install -m 0644 "$work/$name.timer" "$unit.timer"
    systemctl daemon-reload
    systemctl enable --now "$name.timer"
    systemctl is-active --quiet "$name.timer"
    supervisorctl status bifrost-livekit
    rollback=false
    echo "Bifrost installed: wss://$RTC_HOST. Configure the application separately."
}

prepare_recordings() {
    local owner=$1 path=/srv/bifrost/recordings key=/etc/meeting-recordings.key
    [[ $owner =~ ^[a-z][a-z0-9_-]{0,30}$ && $owner != livekit ]] || fail 'Expected the PHP-FPM pool user.'
    local uid
    uid=$(id -u "$owner") || fail 'Check the PHP-FPM pool user.'
    [[ $uid != 0 ]] || fail 'Do not use root for storage.'
    [[ -f $config && -f $stream ]] || fail 'Expected an installed Bifrost host.'
    [[ ! -L /srv/bifrost && ! -L $path && ! -L $key && ! -L /srv/bifrost/recordings.php ]] || fail 'Unexpected storage symlink.'
    php -r 'exit(PHP_VERSION_ID >= 80200 ? 0 : 1);' || fail 'PHP 8.2+ required.'
    php -l "$here/recordings.php"
    if [[ ! -d /srv/bifrost ]]; then install -d -m 0755 -o root -g root /srv/bifrost; fi
    [[ $(stat -c '%u:%a' /srv/bifrost) == 0:755 ]] || fail 'Expected a root-owned /srv/bifrost directory (0755).'
    if [[ ! -e $path ]]; then
        install -d -m 0700 -o "$owner" -g "$(id -gn "$owner")" "$path"
    fi
    [[ -d $path && $(stat -c '%u:%a' "$path") == "$uid:700" ]] || fail 'Unexpected recordings directory or permissions.'
    if [[ ! -e $key ]]; then
        openssl rand -hex -out "$key" 32
        chmod 0400 "$key"
        chown "$owner" "$key"
    fi
    [[ -f $key && $(stat -c '%u:%a' "$key") == "$uid:400" ]] && grep -Eq '^[a-f0-9]{64}$' "$key" ||
        fail 'Check the existing recordings key and its permissions.'
    install -o root -g root -m 0644 "$here/recordings.php" /srv/bifrost/recordings.php
    echo "API files ready. Configure the PHP-FPM location on $RTC_HOST (README section 4). No services reloaded."
}

run_install() {
    if [[ $# == 2 && $1 == --prepare-recordings ]]; then
        load_config "$here/.env"
        lock_host
        prepare_recordings "$2"
        return
    fi
    [[ $# == 1 && ( $1 == --check || $1 == --install ) ]] ||
        fail 'Usage: install.sh --check | --install | --prepare-recordings USER'
    [[ $EUID == 0 && $(uname -s) == Linux ]] || fail 'Run as root on the dedicated Forge host.'
    targets=("$binary" "$config" "$keys" "$settings" "$http" "$stream" "$program" "$script" "$unit.service" "$unit.timer")
    work=$(mktemp -d /etc/nginx/.bifrost-install.XXXXXXXX)
    rollback=false
    switched=false
    candidate=''
    trap cleanup_install EXIT
    candidate=$(mktemp /etc/nginx/.bifrost-candidate.XXXXXXXX)
    cp "$here/.env" "$work/settings"
    load_config "$work/settings"
    lock_host
    preflight
    if [[ $1 == --check ]]; then echo 'Preflight OK. No services changed.'; return; fi
    install_host
}

if [[ ${BASH_SOURCE[0]} == "$0" ]]; then run_install "$@"; fi
