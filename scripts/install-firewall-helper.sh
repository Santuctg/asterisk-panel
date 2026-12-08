#!/usr/bin/env bash
# Install the restricted UFW helper used by System -> Firewall.
set -Eeuo pipefail
[[ ${EUID} -eq 0 ]] || { echo "Run with sudo." >&2; exit 1; }

SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
WEB_USER="${1:-www-data}"
id "$WEB_USER" >/dev/null 2>&1 || { echo "Unknown user: $WEB_USER" >&2; exit 2; }

install -d -m 0755 /usr/local/sbin
install -o root -g root -m 0755 "$SCRIPT_DIR/firewall-helper.sh" /usr/local/sbin/asterisk-panel-firewall

SUDOERS=/etc/sudoers.d/asterisk-panel-firewall
cat >"$SUDOERS" <<EOF
Cmnd_Alias ASTERISK_PANEL_FIREWALL = /usr/local/sbin/asterisk-panel-firewall status, /usr/local/sbin/asterisk-panel-firewall enable, /usr/local/sbin/asterisk-panel-firewall disable, /usr/local/sbin/asterisk-panel-firewall default-incoming *, /usr/local/sbin/asterisk-panel-firewall default-outgoing *, /usr/local/sbin/asterisk-panel-firewall allow-port *, /usr/local/sbin/asterisk-panel-firewall deny-port *, /usr/local/sbin/asterisk-panel-firewall delete-allow-port *, /usr/local/sbin/asterisk-panel-firewall delete-deny-port *, /usr/local/sbin/asterisk-panel-firewall allow-range *, /usr/local/sbin/asterisk-panel-firewall deny-range *, /usr/local/sbin/asterisk-panel-firewall delete-allow-range *, /usr/local/sbin/asterisk-panel-firewall delete-deny-range *, /usr/local/sbin/asterisk-panel-firewall allow-from *, /usr/local/sbin/asterisk-panel-firewall deny-from *, /usr/local/sbin/asterisk-panel-firewall delete-allow-from *, /usr/local/sbin/asterisk-panel-firewall delete-deny-from *
${WEB_USER} ALL=(root) NOPASSWD: ASTERISK_PANEL_FIREWALL
EOF
chmod 0440 "$SUDOERS"
visudo -cf "$SUDOERS" >/dev/null

command -v ufw >/dev/null || echo "NOTE: ufw is not installed; install it with: apt install ufw"

echo "Firewall helper installed: sudo -n /usr/local/sbin/asterisk-panel-firewall status"
