# SSL certificate info via the root helper

Date: 2026-12-07
Status: approved by the user (chat), pending plan execution

## Intent

The System -> SSL / HTTPS and Tenant SSL pages only reflect the panel's own
ACME-DNS workflow. Certificates issued outside the panel (Certbot via
`setup-https.sh`) show "Last certificate issue: -" and (for tenants)
`not_configured`, even though HTTPS is active. Show real certificate metadata
without giving `www-data` access to Let's Encrypt private material.

## Goals

- Show issuer, valid-from, expiry and days-left for the certificate actually
  served for the panel domain and for a tenant domain.
- Keep the panel working exactly as today when the helper is missing or fails.
- Mark a tenant certificate as active when one is installed.
- Flag expired / expiring certificates in the UI.

## Non-goals

- Automatic renewal changes (Certbot already renews).
- Tenant ACME-DNS registration changes.
- Reading private keys in the web process.

## Constraints

- `www-data` must never read `/etc/letsencrypt` (private key lives under
  `archive/`).
- The root helper stays narrowly allow-listed through sudo.
- Domains are validated before any path is built.
- No Composer, PHP 8.2+, PSR-4 `App\` -> `app/`.

## Approaches considered

1. **Extend the root helper with a read-only `inspect` action** (chosen).
   Secure, reuses the existing sudo allowlist, works for both pages.
2. Certbot deploy hook writes a readable metadata JSON. Simpler, but one more
   moving part that goes stale when the hook is missing.
3. Loosen `/etc/letsencrypt` permissions. Rejected: exposes the private key.

## Decisions

- Only one new helper mode, `inspect DOMAIN` (no `inspect-tenant`): the tenant
  domain comes from the tenant row in the panel, so the helper never needs
  database access.
- A shared `App\Services\CertificateInspector` runs the helper for both pages.
- `issued_at` falls back to the certificate's notBefore when the panel did not
  issue the certificate itself.
- Helper output is single-line JSON; the panel degrades silently on failure.
- `inspect` is read-only over public certificate data, so the helper's root
  requirement stays on the issue modes only; production invocations still run
  through sudo as root.
- The helper accepts `CERT_BASE` (default `/etc/letsencrypt`) so the smoke
  test can use a self-signed certificate in a temp dir. Certbot's
  `live/<domain>/cert.pem` symlinks into `archive/` are resolved, and the
  resolved path must stay inside `CERT_BASE`; CR/LF in the domain is rejected
  before any path is built.

## Left to the builder

- Exact field layout in the two views (shared partial
  `themes/default/views/partials/certificate-info.php`).
- Test scaffolding details (fake sudo/helper scripts).
