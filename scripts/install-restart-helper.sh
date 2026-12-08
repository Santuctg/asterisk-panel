#!/usr/bin/env bash
# Install the restricted helper that restarts Asterisk instances after Apply
# config changes SIP transports. Scoped by sudoers: www-data may run exactly
# /usr/local/sbin/asterisk-panel-restart all, nothing else.
set -Eeuo pipefail
[[ ${EUID} -eq 0 ]] || { echo "Run with sudo." >&2; exit 1; }

SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
WEB_USER="${1:-www-data}"
id "$WEB_USER" >/dev/null 2>&1 || { echo "Unknown user: $WEB_USER" >&2; exit 2; }

install -d -m 0755 /usr/local/sbin
install -o root -g root -m 0755 "$SCRIPT_DIR/asterisk-restart-helper.sh" /usr/local/sbin/asterisk-panel-restart

SUDOERS=/etc/sudoers.d/asterisk-panel-restart
cat >"$SUDOERS" <<EOF
Cmnd_Alias ASTERISK_PANEL_RESTART = /usr/local/sbin/asterisk-panel-restart all
${WEB_USER} ALL=(root) NOPASSWD: ASTERISK_PANEL_RESTART
EOF
chmod 0440 "$SUDOERS"
visudo -cf "$SUDOERS" >/dev/null

echo "Restart helper installed: sudo -n /usr/local/sbin/asterisk-panel-restart all"
