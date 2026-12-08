#!/usr/bin/env bash
# Manage UFW for the panel's SIP/RTP/web ports.
# Scoped by sudoers: www-data may run exactly this helper with one of the
# verbs below. Every argument is validated before reaching ufw.
set -Eeuo pipefail

[[ ${EUID} -eq 0 ]] || { echo "This helper must run as root." >&2; exit 1; }
VERB="${1:-}"
shift || true

validate_port() {
    [[ "$1" =~ ^[0-9]{1,5}$ ]] || { echo "Invalid port: $1" >&2; exit 2; }
    # Ports below 1024 are system/SSH/web ports: they are managed over SSH,
    # never from the web, so a compromised panel cannot lock the operator out.
    (( 10#"$1" >= 1024 && 10#"$1" <= 65535 )) || { echo "Port out of range: $1" >&2; exit 2; }
}

validate_proto() {
    [[ "$1" =~ ^(udp|tcp)$ ]] || { echo "Invalid protocol: $1" >&2; exit 2; }
}

validate_range() {
    [[ "$1" =~ ^[0-9]{1,5}:[0-9]{1,5}$ ]] || { echo "Invalid range: $1" >&2; exit 2; }
    local start="${1%%:*}" end="${1##*:}"
    (( 10#"$start" <= 10#"$end" )) || { echo "Invalid range order: $1" >&2; exit 2; }
    (( 10#"$start" >= 1024 )) || { echo "Range start out of range: $1" >&2; exit 2; }
}

case "$VERB" in
    status)
        ufw status verbose
        ;;
    allow-port)
        validate_port "$1"; validate_proto "$2"
        ufw allow "$1/$2" comment "Asterisk Panel"
        ;;
    deny-port)
        validate_port "$1"; validate_proto "$2"
        ufw deny "$1/$2" comment "Asterisk Panel block"
        ;;
    delete-allow-port)
        validate_port "$1"; validate_proto "$2"
        ufw delete allow "$1/$2"
        ;;
    delete-deny-port)
        validate_port "$1"; validate_proto "$2"
        ufw delete deny "$1/$2"
        ;;
    allow-range)
        validate_range "$1"; validate_proto "$2"
        ufw allow "$1/$2" comment "Asterisk Panel"
        ;;
    deny-range)
        validate_range "$1"; validate_proto "$2"
        ufw deny "$1/$2" comment "Asterisk Panel block"
        ;;
    delete-allow-range)
        validate_range "$1"; validate_proto "$2"
        ufw delete allow "$1/$2"
        ;;
    delete-deny-range)
        validate_range "$1"; validate_proto "$2"
        ufw delete deny "$1/$2"
        ;;
    # Turning UFW on must never lock out SSH or the web panel: the vital
    # management ports are allowed first, every time, before enable runs.
    enable)
        for p in 22/tcp 2222/tcp 80/tcp 443/tcp; do
            ufw allow "$p" comment "Asterisk Panel management" >/dev/null || true
        done
        ufw --force enable
        ;;
    disable)
        ufw disable
        ;;
    *)
        echo "Usage: asterisk-panel-firewall status | enable | disable | {allow,deny,delete-allow,delete-deny}-{port|range} SPEC PROTO" >&2
        exit 2
        ;;
esac
