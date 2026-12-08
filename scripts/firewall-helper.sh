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
    (( 10#"$1" >= 1 && 10#"$1" <= 65535 )) || { echo "Port out of range: $1" >&2; exit 2; }
}

validate_proto() {
    [[ "$1" =~ ^(udp|tcp)$ ]] || { echo "Invalid protocol: $1" >&2; exit 2; }
}

validate_range() {
    [[ "$1" =~ ^[0-9]{1,5}:[0-9]{1,5}$ ]] || { echo "Invalid range: $1" >&2; exit 2; }
    local start="${1%%:*}" end="${1##*:}"
    (( 10#"$start" <= 10#"$end" )) || { echo "Invalid range order: $1" >&2; exit 2; }
    (( 10#"$start" >= 1 )) || { echo "Range start out of range: $1" >&2; exit 2; }
}

# Idempotently drop inbound UDP 5070-5099 (the internal Asterisk listener
# band) before the conntrack ESTABLISHED accept in ufw's before.rules.
protect_internal_listeners() {
    local BR=/etc/ufw/before.rules
    [[ -f "$BR" ]] || return 0
    grep -q "ASTERISK_PANEL_INTERNAL" "$BR" && return 0
    sed -i '/-A ufw-before-input -i lo -j ACCEPT/a\
# ASTERISK_PANEL_INTERNAL: per-tenant Asterisk listeners are proxy-only\
-A ufw-before-input -p udp -m udp --dport 5070:5099 -j DROP' "$BR"
    ufw reload >/dev/null 2>&1 || true
}

validate_port_or_range() {
    if [[ "$1" =~ : ]]; then validate_range "$1"; else validate_port "$1"; fi
}

validate_cidr() {
    local spec="$1"
    [[ "$spec" =~ ^[0-9./:a-fA-F]{1,45}$ ]] || { echo "Invalid address: $1" >&2; exit 2; }
    # IPv4 a.b.c.d or a.b.c.d/prefix (IPv4-mapped v6 like ::/0 also allowed).
    [[ "$spec" =~ ^[0-9.]+(/[0-9]{1,2})?$ ]] || { echo "Only IPv4 addresses or CIDRs are supported: $1" >&2; exit 2; }
    local addr="${spec%%/*}"
    local IFS='.'
    read -r o1 o2 o3 o4 extra <<< "$addr"
    [[ -z "${extra:-}" ]] || { echo "Invalid address: $1" >&2; exit 2; }
    for o in "$o1" "$o2" "$o3" "$o4"; do
        [[ "$o" =~ ^[0-9]{1,3}$ ]] && (( 10#"$o" <= 255 )) || { echo "Invalid address: $1" >&2; exit 2; }
    done
    if [[ "$spec" == */* ]]; then
        local pfx="${spec##*/}"
        [[ "$pfx" =~ ^[0-9]{1,2}$ ]] && (( 10#"$pfx" <= 32 )) || { echo "Invalid prefix: $1" >&2; exit 2; }
    fi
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
    # Zone rules: scoped to a source address or CIDR (named zones live in the
    # panel database; each CIDR becomes one ufw rule).
    allow-from)
        validate_cidr "$1"; validate_port_or_range "$2"; validate_proto "$3"
        ufw allow from "$1" to any port "$2" proto "$3" comment "Asterisk Panel zone"
        ;;
    deny-from)
        validate_cidr "$1"; validate_port_or_range "$2"; validate_proto "$3"
        ufw deny from "$1" to any port "$2" proto "$3" comment "Asterisk Panel zone"
        ;;
    delete-allow-from)
        validate_cidr "$1"; validate_port_or_range "$2"; validate_proto "$3"
        ufw delete allow from "$1" to any port "$2" proto "$3"
        ;;
    delete-deny-from)
        validate_cidr "$1"; validate_port_or_range "$2"; validate_proto "$3"
        ufw delete deny from "$1" to any port "$2" proto "$3"
        ;;
    # Default policies for traffic that matches no rule at all.
    default-incoming)
        [[ "${1:-}" =~ ^(deny|allow)$ ]] || { echo "Invalid policy: $1" >&2; exit 2; }
        ufw default "$1" incoming
        ;;
    default-outgoing)
        [[ "${1:-}" =~ ^(deny|allow)$ ]] || { echo "Invalid policy: $1" >&2; exit 2; }
        ufw default "$1" outgoing
        ;;
    # Turning UFW on must never lock out SSH or the web panel: the vital
    # management ports are allowed first, every time, before enable runs.
    # Per-tenant Asterisk listeners (5070+) are proxy-only: they are dropped
    # BEFORE conntrack classification, so qualify traffic cannot keep dead
    # registrations alive through the ESTABLISHED exception.
    enable)
        protect_internal_listeners
        for p in 22/tcp 2222/tcp 80/tcp 443/tcp; do
            ufw allow "$p" comment "Asterisk Panel management" >/dev/null || true
        done
        ufw --force enable
        ;;
    disable)
        ufw disable
        ;;
    *)
        echo "Usage: asterisk-panel-firewall status | enable | disable | {allow,deny,delete-allow,delete-deny}-{port|range} SPEC PROTO | {allow,deny,delete-allow,delete-deny}-from CIDR PORT PROTO" >&2
        exit 2
        ;;
esac
