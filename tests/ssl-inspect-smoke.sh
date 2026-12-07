#!/usr/bin/env bash
# Smoke-test the read-only `inspect` mode of the SSL helper.
set -Eeuo pipefail
ROOT="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

# Certbot layout: live/<domain>/cert.pem is a symlink into archive/.
LE="$TMP/le"
mkdir -p "$LE/live/pbx.example.com" "$LE/archive/pbx.example.com"
openssl req -x509 -newkey rsa:2048 -sha256 -nodes -days 30 \
    -subj "/CN=pbx.example.com" \
    -keyout "$TMP/key.pem" -out "$LE/archive/pbx.example.com/cert1.pem" >/dev/null 2>&1
ln -s ../../archive/pbx.example.com/cert1.pem "$LE/live/pbx.example.com/cert.pem"

out="$(CERT_BASE="$LE" bash "$ROOT/scripts/acme-dns-ssl-helper.sh" inspect pbx.example.com)"
python3 - "$out" <<'PY'
import json, sys
info = json.loads(sys.argv[1])
assert info["domain"] == "pbx.example.com", info
assert "pbx.example.com" in info["subject"], info
assert info["issuer"], info
assert info["not_before"] and info["not_after"], info
assert 0 < info["days_left"] <= 30, info
PY

for bad in '../../etc' 'not a domain' 'localhost'; do
    if CERT_BASE="$LE" bash "$ROOT/scripts/acme-dns-ssl-helper.sh" inspect "$bad" >/dev/null 2>&1; then
        echo "inspect accepted an invalid domain: $bad" >&2; exit 1
    fi
done
if CERT_BASE="$LE" bash "$ROOT/scripts/acme-dns-ssl-helper.sh" inspect $'evil.com\n' >/dev/null 2>&1; then
    echo "inspect accepted a domain with a trailing newline" >&2; exit 1
fi
if CERT_BASE="$LE" bash "$ROOT/scripts/acme-dns-ssl-helper.sh" inspect missing.example.com >/dev/null 2>&1; then
    echo "inspect accepted a missing certificate" >&2; exit 1
fi

mkdir -p "$LE/live/escape.example.com"
ln -s /etc/hosts "$LE/live/escape.example.com/cert.pem"
if CERT_BASE="$LE" bash "$ROOT/scripts/acme-dns-ssl-helper.sh" inspect escape.example.com >/dev/null 2>&1; then
    echo "inspect followed a certificate symlink outside the Let's Encrypt tree" >&2; exit 1
fi

grep -Eq 'asterisk-panel-ssl inspect \*' "$ROOT/scripts/install-web-ssl-helper.sh" || {
    echo "sudoers allowlist is missing the inspect action" >&2; exit 1
}
echo "SSL inspect smoke checks passed."
