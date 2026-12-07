#!/usr/bin/env bash
set -Eeuo pipefail
umask 077

MODE="${1:-}"
CERT_BASE="${CERT_BASE:-/etc/letsencrypt}"

inspect_cert() {
    local domain cert
    domain="$(printf '%s' "$1" | tr '[:upper:]' '[:lower:]')"
    [[ "$domain" != *$'\n'* && "$domain" != *$'\r'* ]] || { echo "Invalid certificate domain." >&2; exit 2; }
    [[ "$domain" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] || { echo "Invalid certificate domain." >&2; exit 2; }
    cert="${CERT_BASE%/}/live/${domain}/cert.pem"
    [[ -e "$cert" ]] || { echo "No installed certificate for ${domain}." >&2; exit 3; }
    python3 - "$cert" "$domain" "$CERT_BASE" <<'PY'
import datetime, json, os, re, subprocess, sys

cert, domain, base = sys.argv[1], sys.argv[2], sys.argv[3]
# Certbot's live/ entries are symlinks into archive/; resolve them but never
# leave the Let's Encrypt tree.
real = os.path.realpath(cert)
root = os.path.realpath(base)
if os.path.commonpath([real, root]) != root or not os.path.isfile(real):
    print(f"No installed certificate for {domain}.", file=sys.stderr)
    sys.exit(3)
cert = real

def openssl(*args):
    return subprocess.check_output(["openssl", "x509", "-in", cert, "-noout", *args], text=True)

def one_line(value):
    return " ".join(value.split())

def field(flag):
    output = openssl(flag, "-nameopt", "RFC2253")
    return output.split("=", 1)[1].strip() if "=" in output else ""

def stamp(flag):
    raw = one_line(openssl(flag).split("=", 1)[1]).replace(" GMT", "")
    return datetime.datetime.strptime(raw, "%b %d %H:%M:%S %Y").replace(tzinfo=datetime.timezone.utc)

not_before = stamp("-startdate")
not_after = stamp("-enddate")
now = datetime.datetime.now(datetime.timezone.utc)
text = subprocess.check_output(["openssl", "x509", "-in", cert, "-noout", "-text"], text=True)
sans = ",".join(re.findall(r"DNS:([A-Za-z0-9*._-]+)", text))
print(json.dumps({
    "domain": domain,
    "subject": field("-subject"),
    "issuer": field("-issuer"),
    "not_before": not_before.isoformat().replace("+00:00", "Z"),
    "not_after": not_after.isoformat().replace("+00:00", "Z"),
    "days_left": (not_after - now).days,
    "sans": sans,
}))
PY
}

# Inspect is read-only over the public certificate. It still runs through
# sudo as root in production, but does not require root itself.
if [[ "$MODE" == inspect && $# -eq 2 ]]; then
    inspect_cert "$2"
    exit 0
fi

[[ ${EUID} -eq 0 ]] || { echo "This helper must run as root." >&2; exit 1; }
if [[ "$MODE" == issue && $# -eq 1 ]]; then
    STATE_NAME=acme-dns.json
elif [[ "$MODE" == issue-tenant && $# -eq 2 && "${2:-}" =~ ^[1-9][0-9]*$ ]]; then
    STATE_NAME="tenant-${2}.json"
else
    echo "Usage: asterisk-panel-ssl issue | issue-tenant TENANT_ID | inspect DOMAIN" >&2; exit 2
fi
[[ -f /etc/asterisk-panel/ssl-helper.conf && ! -L /etc/asterisk-panel/ssl-helper.conf ]] || { echo "Helper configuration is missing." >&2; exit 1; }
source /etc/asterisk-panel/ssl-helper.conf

STATE_FILE="${APP_ROOT}/storage/acme/${STATE_NAME}"
TEMPLATE=/usr/local/lib/asterisk-panel/nginx-https.conf.template
if [[ "$MODE" == issue-tenant ]]; then TEMPLATE=/usr/local/lib/asterisk-panel/nginx-tenant-https.conf.template; fi
AUTH_HOOK=/usr/local/lib/asterisk-panel/acme-dns-auth
CLEANUP_HOOK=/usr/local/lib/asterisk-panel/acme-dns-cleanup
SITE=/etc/nginx/sites-available/asterisk-panel
if [[ "$MODE" == issue-tenant ]]; then SITE="/etc/nginx/sites-available/asterisk-panel-tenant-${2}"; fi

[[ -f "$STATE_FILE" && ! -L "$STATE_FILE" ]] || { echo "Secure ACME-DNS registration is missing." >&2; exit 1; }
[[ -f "$TEMPLATE" && ! -L "$TEMPLATE" ]] || { echo "Nginx template is missing." >&2; exit 1; }
[[ -x "$AUTH_HOOK" && -x "$CLEANUP_HOOK" ]] || { echo "Certbot hooks are missing." >&2; exit 1; }
[[ -S "$PHP_SOCKET" ]] || { echo "Configured PHP-FPM socket does not exist." >&2; exit 1; }

mapfile -t STATE < <(python3 - "$STATE_FILE" <<'PY'
import json, sys
with open(sys.argv[1], encoding="utf-8") as handle:
    state = json.load(handle)
for key in ("domain", "email", "api_base", "username", "password", "subdomain", "fulldomain"):
    print(state.get(key, ""))
PY
)
DOMAIN="${STATE[0]:-}"
EMAIL="${STATE[1]:-}"
API_BASE="${STATE[2]:-}"
USERNAME="${STATE[3]:-}"
PASSWORD="${STATE[4]:-}"
SUBDOMAIN="${STATE[5]:-}"
FULLDOMAIN="${STATE[6]:-}"

[[ "$DOMAIN" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] || { echo "Invalid certificate domain." >&2; exit 1; }
[[ "$EMAIL" =~ ^[^[:space:]@]+@[^[:space:]@]+\.[^[:space:]@]+$ ]] || { echo "Invalid certificate email." >&2; exit 1; }
[[ "$API_BASE" == "https://auth.acme-dns.io" ]] || { echo "Only hosted auth.acme-dns.io is allowed." >&2; exit 1; }
[[ "$USERNAME" =~ ^[A-Za-z0-9_-]{20,}$ && "$PASSWORD" =~ ^[A-Za-z0-9_-]{20,}$ ]] || { echo "Invalid ACME-DNS credentials." >&2; exit 1; }
[[ "$SUBDOMAIN" =~ ^[A-Za-z0-9-]{20,}$ ]] || { echo "Invalid ACME-DNS subdomain." >&2; exit 1; }
[[ "$FULLDOMAIN" == "${SUBDOMAIN}.auth.acme-dns.io" ]] || { echo "Invalid ACME-DNS target." >&2; exit 1; }

EXPECTED="${FULLDOMAIN}."
VISIBLE="$(dig +short CNAME "_acme-challenge.${DOMAIN}" | tail -n 1)"
[[ "${VISIBLE,,}" == "${EXPECTED,,}" ]] || { echo "Required public CNAME is not visible." >&2; exit 1; }

DEPLOY_HOOK='systemctl reload nginx'
if [[ "$MODE" == issue ]]; then DEPLOY_HOOK=/usr/local/lib/asterisk-panel/deploy-sip-tls-cert; fi
certbot certonly --manual --preferred-challenges dns \
    --manual-auth-hook "$AUTH_HOOK" \
    --manual-cleanup-hook "$CLEANUP_HOOK" \
    --deploy-hook "$DEPLOY_HOOK" \
    --non-interactive --agree-tos --email "$EMAIL" \
    --cert-name "$DOMAIN" --force-renewal -d "$DOMAIN"

[[ -f "/etc/letsencrypt/live/${DOMAIN}/fullchain.pem" ]] || { echo "Certbot did not create the expected certificate." >&2; exit 1; }

if [[ "$MODE" == issue ]]; then
    install -d -o root -g asterisk -m 0750 /etc/asterisk/keys
    install -o root -g asterisk -m 0640 "/etc/letsencrypt/live/${DOMAIN}/fullchain.pem" /etc/asterisk/keys/asterisk-panel.crt
    install -o root -g asterisk -m 0640 "/etc/letsencrypt/live/${DOMAIN}/privkey.pem" /etc/asterisk/keys/asterisk-panel.key
    if systemctl is-active --quiet asterisk; then asterisk -rx 'pjsip reload' >/dev/null || true; fi
fi

escape_sed() { printf '%s' "$1" | sed 's/[&|]/\\&/g'; }
sed \
    -e "s|__DOMAIN__|$(escape_sed "$DOMAIN")|g" \
    -e "s|__PUBLIC_ROOT__|$(escape_sed "${APP_ROOT%/}/public")|g" \
    -e "s|__PHP_SOCKET__|$(escape_sed "$PHP_SOCKET")|g" \
    "$TEMPLATE" >"${SITE}.tmp"
install -o root -g root -m 0644 "${SITE}.tmp" "$SITE"
rm -f "${SITE}.tmp"
ENABLED_NAME=asterisk-panel
if [[ "$MODE" == issue-tenant ]]; then ENABLED_NAME="asterisk-panel-tenant-${2}"; fi
ln -sfn "$SITE" "/etc/nginx/sites-enabled/${ENABLED_NAME}"
mkdir -p /var/www/letsencrypt/.well-known/acme-challenge

nginx -t
systemctl enable --now nginx
systemctl reload nginx
systemctl enable --now certbot.timer 2>/dev/null || true

echo "HTTPS activated successfully for ${DOMAIN}."
