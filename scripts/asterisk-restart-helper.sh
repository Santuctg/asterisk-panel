#!/usr/bin/env bash
# Restart Asterisk instances whose transports changed after Apply config.
# Restricted by sudoers: www-data may run exactly this helper, nothing else.
set -Eeuo pipefail

[[ ${EUID} -eq 0 ]] || { echo "This helper must run as root." >&2; exit 1; }
MODE="${1:-}"
case "$MODE" in
    all)
        systemctl restart asterisk
        for unit in /etc/systemd/system/multi-user.target.wants/asterisk@*.service; do
            [[ -e "$unit" ]] || continue
            name="$(basename "$unit")"
            systemctl restart "${name%.service}"
        done
        ;;
    *)
        echo "Usage: asterisk-panel-restart all" >&2
        exit 2
        ;;
esac

echo "Asterisk instances restarted."
