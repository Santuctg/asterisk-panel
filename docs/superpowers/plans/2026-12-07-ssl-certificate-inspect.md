# SSL Certificate Info Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Display real certificate metadata (issuer, valid-from, expiry, days left) on the System SSL and Tenant SSL pages by adding a read-only `inspect` action to the existing allow-listed root helper.

**Architecture:** The root helper (`/usr/local/sbin/asterisk-panel-ssl`) gains `inspect DOMAIN`, which reads the public `cert.pem` under `/etc/letsencrypt/live` and prints JSON. A shared PHP service calls it through sudo, and both SSL managers merge the result into their view state. The web user never touches `/etc/letsencrypt`.

**Tech Stack:** PHP 8.2+ (no Composer), Bash, OpenSSL, Python 3 (already required by the helper), sudo.

**Spec:** `docs/superpowers/specs/2026-12-07-ssl-certificate-inspect-design.md`

## Global Constraints

- PHP 8.2+; PSR-4 `App\` -> `app/`; no Composer, no new dependencies.
- `www-data` must never read `/etc/letsencrypt`; only the root helper reads the public cert.
- Domain regex before any path use: `^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$`.
- Helper prints one JSON object per line on stdout; errors go to stderr with a nonzero exit.
- Helper exit codes for inspect: `0` success, `2` invalid usage/domain, `3` no certificate.
- The panel degrades silently: no exception, warning or fatal when the helper is missing, denied or failing.
- Existing bash-4-only code in the helper (`${x,,}` on the issue path) may stay; new inspect code must run on bash 3.2 so the smoke test works on macOS.
- No caching: every page view re-reads the certificate so renewals appear immediately.

## Review Focus

- Malicious domain input from a compromised panel (`../../etc`, spaces, newline) -> rejected before any file path is built; the helper must never read outside `CERT_BASE`.
- Helper unavailable or sudo denied (allowlist not reinstalled) -> both pages render exactly as today, no fatal error.
- Certificate exists but `www-data` cannot read it -> info still shown, because it comes from the helper, not from PHP file reads.
- Expired certificate -> `days_left <= 0` rendered as an "Expired" badge, not as a huge positive number.
- Certbot renewal -> new expiry appears on the next page load with no panel restart (no cached state).

---

### Task 1: `inspect` mode in the SSL helper

**Files:**
- Modify: `scripts/acme-dns-ssl-helper.sh:5-13`
- Create: `tests/ssl-inspect-smoke.sh`

**Interfaces:**
- Produces: `asterisk-panel-ssl inspect <domain>` -> stdout JSON with keys `domain`, `subject`, `issuer`, `not_before`, `not_after` (ISO-8601 UTC, `...Z`), `days_left` (int), `sans` (comma-separated DNS names, may be empty).
- Produces: env override `CERT_BASE` (default `/etc/letsencrypt/live`) for tests.
- Consumed later by: `CertificateInspector` (Task 3).

- [ ] **Step 1: Write the failing smoke test**

Create `tests/ssl-inspect-smoke.sh`:

```bash
#!/usr/bin/env bash
# Smoke-test the read-only `inspect` mode of the SSL helper.
set -Eeuo pipefail
ROOT="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

mkdir -p "$TMP/live/pbx.example.com"
openssl req -x509 -newkey rsa:2048 -sha256 -nodes -days 30 \
    -subj "/CN=pbx.example.com" \
    -keyout "$TMP/key.pem" -out "$TMP/live/pbx.example.com/cert.pem" >/dev/null 2>&1

out="$(CERT_BASE="$TMP/live" bash "$ROOT/scripts/acme-dns-ssl-helper.sh" inspect pbx.example.com)"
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
    if CERT_BASE="$TMP/live" bash "$ROOT/scripts/acme-dns-ssl-helper.sh" inspect "$bad" >/dev/null 2>&1; then
        echo "inspect accepted an invalid domain: $bad" >&2; exit 1
    fi
done
if CERT_BASE="$TMP/live" bash "$ROOT/scripts/acme-dns-ssl-helper.sh" inspect missing.example.com >/dev/null 2>&1; then
    echo "inspect accepted a missing certificate" >&2; exit 1
fi
echo "SSL inspect smoke checks passed."
```

- [ ] **Step 2: Run it to verify it fails**

Run: `bash tests/ssl-inspect-smoke.sh`
Expected: FAIL - the helper prints its usage/root error and the JSON assertion raises.

- [ ] **Step 3: Implement `inspect`**

In `scripts/acme-dns-ssl-helper.sh`:
- Add `CERT_BASE="${CERT_BASE:-/etc/letsencrypt/live}"` next to `MODE`.
- Add `inspect_cert()`: lowercase the argument with `tr` (not `${x,,}`), validate the global domain regex, build `cert="${CERT_BASE%/}/${domain}/cert.pem"`, require `-f` and not `-L`, then run a `python3 - "$cert" "$domain"` heredoc that:
  - gets subject/issuer with `openssl x509 -noout -subject|-issuer -nameopt RFC2253` and strips the `subject=`/`issuer=` prefix;
  - parses `-startdate`/`-enddate`, removing the trailing ` GMT`, with `datetime.strptime(raw, "%b %d %H:%M:%S %Y")` and UTC tz;
  - takes SANs from `openssl x509 -noout -text` with `re.findall(r"DNS:([A-Za-z0-9*._-]+)", text)` joined by commas;
  - prints `json.dumps({...})` with `days_left = (not_after - now).days`.
- Handle `inspect` before the root check: `if [[ "$MODE" == inspect && $# -eq 2 ]]; then inspect_cert "$2"; exit 0; fi` (inspect is read-only over public data; production still invokes it via sudo as root).
- Keep the root check for `issue`/`issue-tenant`, and update the usage line to `Usage: asterisk-panel-ssl issue | issue-tenant TENANT_ID | inspect DOMAIN`.
- Exit `2` for a bad domain, `3` when no certificate exists.

- [ ] **Step 4: Run the smoke test to verify it passes**

Run: `bash tests/ssl-inspect-smoke.sh`
Expected: `SSL inspect smoke checks passed.`

- [ ] **Step 5: Commit**

```bash
git add scripts/acme-dns-ssl-helper.sh tests/ssl-inspect-smoke.sh
git commit -m "feat(ssl): add read-only inspect mode to the root helper"
```

---

### Task 2: Allow the web user to run `inspect`

**Files:**
- Modify: `scripts/install-web-ssl-helper.sh:76-84`
- Modify: `tests/ssl-inspect-smoke.sh` (static assertion)

**Interfaces:**
- Consumes: helper `inspect` from Task 1.
- Produces: sudoers rule allowing `${WEB_USER}` to run `/usr/local/sbin/asterisk-panel-ssl inspect *` as root without a password.

- [ ] **Step 1: Add the failing assertion**

At the end of `tests/ssl-inspect-smoke.sh`, before the final echo:

```bash
grep -Eq 'asterisk-panel-ssl inspect \*' "$ROOT/scripts/install-web-ssl-helper.sh" || {
    echo "sudoers allowlist is missing the inspect action" >&2; exit 1
}
```

- [ ] **Step 2: Run it to verify it fails**

Run: `bash tests/ssl-inspect-smoke.sh`
Expected: FAIL - `sudoers allowlist is missing the inspect action`.

- [ ] **Step 3: Add the sudoers alias**

In `scripts/install-web-ssl-helper.sh`:

```bash
Cmnd_Alias ASTERISK_PANEL_SSL_INSPECT = /usr/local/sbin/asterisk-panel-ssl inspect *
```

and

```bash
${WEB_USER} ALL=(root) NOPASSWD: ASTERISK_PANEL_SSL_INSPECT
```

The helper itself enforces the FQDN regex and requires exactly one argument, so the wildcard cannot reach anything else.

- [ ] **Step 4: Run the smoke test to verify it passes**

Run: `bash tests/ssl-inspect-smoke.sh`
Expected: `SSL inspect smoke checks passed.`
On a Linux host with sudo installed also run `visudo -cf /etc/sudoers.d/asterisk-panel-ssl` after reinstalling on the server; on macOS only the string check runs.

- [ ] **Step 5: Commit**

```bash
git add scripts/install-web-ssl-helper.sh tests/ssl-inspect-smoke.sh
git commit -m "feat(ssl): allow the web user to run the inspect helper"
```

---

### Task 3: `CertificateInspector` service

**Files:**
- Create: `app/Services/CertificateInspector.php`
- Create: `tests/certificate-inspector-smoke.php`

**Interfaces:**
- Consumes: `Config` keys `ssl.sudo` / `ssl.helper` (already exist, env-overridable via `SSL_SUDO_BIN` / `SSL_HELPER_BIN`).
- Produces: `App\Services\CertificateInspector::inspect(string $domain): array` with only valid keys among `issuer` (string), `not_before` (string), `not_after` (string), `days_left` (int), `sans` (string). Returns `[]` on invalid domain, missing helper, denied sudo, non-zero exit, or invalid JSON.

- [ ] **Step 1: Write the failing test**

Create `tests/certificate-inspector-smoke.php`:

```php
<?php
declare(strict_types=1);
define('BASE_PATH', dirname(__DIR__));
define('PUBLIC_PATH', BASE_PATH . '/public');
$tmp = sys_get_temp_dir() . '/cert-inspector-' . getmypid();
@mkdir($tmp, 0700, true);
file_put_contents("$tmp/fake-sudo", "#!/usr/bin/env bash\nshift\nexec \"\$@\"\n");
file_put_contents("$tmp/fake-helper", <<<'SH'
#!/usr/bin/env bash
if [[ "${1:-}" == inspect && "${2:-}" == pbx.example.com ]]; then
    echo '{"domain":"pbx.example.com","subject":"CN=pbx.example.com","issuer":"CN=Test CA","not_before":"2026-01-01T00:00:00Z","not_after":"2026-12-31T00:00:00Z","days_left":24,"sans":"DNS:pbx.example.com"}'
    exit 0
fi
exit 3
SH);
chmod("$tmp/fake-sudo", 0755);
chmod("$tmp/fake-helper", 0755);
putenv("SSL_SUDO_BIN=$tmp/fake-sudo");
putenv("SSL_HELPER_BIN=$tmp/fake-helper");
require BASE_PATH . '/app/bootstrap.php';

$inspector = new App\Services\CertificateInspector();
$info = $inspector->inspect('pbx.example.com');
if (($info['issuer'] ?? '') !== 'CN=Test CA'
    || ($info['days_left'] ?? null) !== 24
    || ($info['not_after'] ?? '') !== '2026-12-31T00:00:00Z') {
    throw new RuntimeException('Certificate inspector did not parse helper output.');
}
if ($inspector->inspect('../../etc') !== []) {
    throw new RuntimeException('Certificate inspector accepted an invalid domain.');
}
if ($inspector->inspect('missing.example.com') !== []) {
    throw new RuntimeException('Certificate inspector ignored a helper failure.');
}
@unlink("$tmp/fake-sudo"); @unlink("$tmp/fake-helper"); @rmdir($tmp);
echo "Certificate inspector smoke checks passed.\n";
```

- [ ] **Step 2: Run it to verify it fails**

Run: `php tests/certificate-inspector-smoke.php`
Expected: FAIL - class `App\Services\CertificateInspector` not found.

- [ ] **Step 3: Implement the service**

`app/Services/CertificateInspector.php`, `final class` in namespace `App\Services` using `App\Core\Config`:
- Lowercase + trim the trailing dot; return `[]` unless it matches the global domain regex.
- Resolve `$sudo` (`ssl.sudo`, default `/usr/bin/sudo`) and `$helper` (`ssl.helper`, default `/usr/local/sbin/asterisk-panel-ssl`); return `[]` if `proc_open` is unavailable or either is not executable.
- `proc_open([$sudo, '-n', $helper, 'inspect', $domain], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes)`.
- Read stdout, close the pipe; return `[]` unless `proc_close($process) === 0`.
- `json_decode(trim($output), true)`; require `($decoded['domain'] ?? '') === $domain`; copy only `issuer`, `not_before`, `not_after`, `days_left`, `sans` when they are string/int.

- [ ] **Step 4: Run the test to verify it passes**

Run: `php tests/certificate-inspector-smoke.php`
Expected: `Certificate inspector smoke checks passed.`

- [ ] **Step 5: Commit**

```bash
git add app/Services/CertificateInspector.php tests/certificate-inspector-smoke.php
git commit -m "feat(ssl): add certificate inspector service"
```

---

### Task 4: System SSL page shows certificate info

**Files:**
- Modify: `app/Services/SslManager.php:22-76`
- Modify: `themes/default/views/system/ssl.php`
- Create: `themes/default/views/partials/certificate-info.php`
- Create: `tests/ssl-info-smoke.php`

**Interfaces:**
- Consumes: `CertificateInspector::inspect()` from Task 3.
- Produces: `SslManager::publicState()` keys `certificate_issuer`, `certificate_not_before`, `certificate_expiry`, `certificate_days_left`, and an `issued_at` fallback equal to the cert's notBefore when the panel did not issue it.
- Produces: partial `themes/default/views/partials/certificate-info.php` rendered with `require dirname(__DIR__) . '/partials/certificate-info.php';`, reading `$ssl`.

- [ ] **Step 1: Write the failing test**

Create `tests/ssl-info-smoke.php`:

```php
<?php
declare(strict_types=1);
define('BASE_PATH', dirname(__DIR__));
define('PUBLIC_PATH', BASE_PATH . '/public');
putenv('DB_DRIVER=sqlite'); putenv('DB_NAME=:memory:'); putenv('APP_URL=https://panel.example.com');
$tmp = sys_get_temp_dir() . '/ssl-info-' . getmypid();
@mkdir($tmp, 0700, true);
file_put_contents("$tmp/fake-sudo", "#!/usr/bin/env bash\nshift\nexec \"\$@\"\n");
file_put_contents("$tmp/fake-helper", <<<'SH'
#!/usr/bin/env bash
case "${2:-}" in
    panel.example.com)
        echo '{"domain":"panel.example.com","issuer":"CN=Test CA","not_before":"2026-01-01T00:00:00Z","not_after":"2026-12-31T00:00:00Z","days_left":24,"sans":"DNS:panel.example.com"}';;
    pbx.customer.example)
        echo '{"domain":"pbx.customer.example","issuer":"CN=Test CA","not_before":"2026-02-01T00:00:00Z","not_after":"2026-11-30T00:00:00Z","days_left":-5,"sans":"DNS:pbx.customer.example"}';;
    *) exit 3;;
esac
SH);
chmod("$tmp/fake-sudo", 0755);
chmod("$tmp/fake-helper", 0755);
putenv("SSL_SUDO_BIN=$tmp/fake-sudo");
putenv("SSL_HELPER_BIN=$tmp/fake-helper");
$_SERVER['HTTPS'] = 'on';
require BASE_PATH . '/app/bootstrap.php';
$app = App\Core\App::getInstance(); $app->boot(); $db = $app->db();
foreach (require BASE_PATH . '/resources/config/schema.php' as $sql) { $db->exec($sql); }

$system = (new App\Services\SslManager())->publicState();
if (($system['certificate_expiry'] ?? '') !== '2026-12-31T00:00:00Z'
    || ($system['certificate_days_left'] ?? null) !== 24
    || ($system['issued_at'] ?? '') !== '2026-01-01T00:00:00Z') {
    throw new RuntimeException('System SSL certificate info was not merged.');
}
if (($system['status'] ?? '') !== 'active') {
    throw new RuntimeException('System SSL status is not active.');
}

$tid = $db->insert('tenants', ['name' => 'Tenant', 'context' => 'tenant', 'domain' => 'pbx.customer.example', 'contact_email' => 'admin@customer.example', 'enabled' => 1]);
$tenant = (new App\Services\TenantSslManager($tid))->publicState();
if (($tenant['status'] ?? '') !== 'active'
    || ($tenant['certificate_days_left'] ?? null) !== -5
    || ($tenant['certificate_expiry'] ?? '') !== '2026-11-30T00:00:00Z') {
    throw new RuntimeException('Tenant SSL certificate info was not merged.');
}
foreach (['system', 'tenants'] as $page) {
    $view = file_get_contents(BASE_PATH . "/themes/default/views/$page/ssl.php");
    if (!str_contains($view, 'partials/certificate-info.php')) {
        throw new RuntimeException("$page SSL view does not render certificate info.");
    }
}
@unlink("$tmp/fake-sudo"); @unlink("$tmp/fake-helper"); @rmdir($tmp);
echo "SSL info smoke checks passed.\n";
```

Note: the tenant half belongs to Task 5; for Task 4 run only up to the system assertions by temporarily keeping the tenant block commented? No - keep the test whole and accept that it fails at the tenant assertion until Task 5. But TDD wants a failing test for this task that passes after it. Split: Task 4 creates the file with the system part only; Task 5 appends the tenant part.

- [ ] **Step 2: Run it to verify it fails**

Run: `php tests/ssl-info-smoke.php`
Expected: FAIL - `System SSL certificate info was not merged.`

- [ ] **Step 3: Merge the info in `SslManager::publicState()`**

After `mergeInstalledCertificate()` and the `helper_ready` assignment:

```php
$state = array_merge($state, $this->certificateInfo($state));
```

Private method:

```php
private function certificateInfo(array $state): array
{
    if (empty($state['certificate_present'])) { return []; }
    $domain = (string) ($state['certificate_domain'] ?? $state['domain'] ?? '');
    $info = (new CertificateInspector())->inspect($domain);
    if ($info === []) { return []; }
    $merged = [
        'certificate_issuer'     => $info['issuer'] ?? null,
        'certificate_not_before' => $info['not_before'] ?? null,
        'certificate_expiry'     => $info['not_after'] ?? ($state['certificate_expiry'] ?? null),
        'certificate_days_left'  => $info['days_left'] ?? null,
    ];
    if (empty($state['issued_at']) && !empty($info['not_before'])) {
        $merged['issued_at'] = $info['not_before'];
    }
    return $merged;
}
```

- [ ] **Step 4: Create the shared partial and use it in the system view**

`themes/default/views/partials/certificate-info.php`:

```php
<?php
/** @var array $ssl */
?>
<?php if (!empty($ssl['certificate_not_before']) || !empty($ssl['certificate_expiry'])): ?>
<div class="form-grid mt-3">
    <div class="field"><label>Issuer</label><div><?= e($ssl['certificate_issuer'] ?? '—') ?></div></div>
    <div class="field"><label>Valid from</label><div><?= e($ssl['certificate_not_before'] ?? '—') ?></div></div>
    <div class="field"><label>Expires</label><div><?= e($ssl['certificate_expiry'] ?? '—') ?></div></div>
    <div class="field">
        <label>Days left</label>
        <?php $days = $ssl['certificate_days_left'] ?? null; ?>
        <div>
            <?= $days === null ? '—' : e((string) $days) ?>
            <?php if (is_int($days) && $days <= 0): ?><span class="badge red"><span class="dot"></span>Expired</span><?php endif; ?>
            <?php if (is_int($days) && $days > 0 && $days <= 14): ?><span class="badge amber"><span class="dot"></span>Renew soon</span><?php endif; ?>
        </div>
    </div>
</div>
<?php endif; ?>
```

In `themes/default/views/system/ssl.php`: inside the "HTTPS is already active" card body, replace the single expiry hint with `<?php require dirname(__DIR__) . '/partials/certificate-info.php'; ?>`. Also add the same require at the end of the "Certificate status" card body, guarded by `<?php if (!empty($ssl['certificate_expiry'])): ?>`.

- [ ] **Step 5: Run the test to verify it passes**

Run: `php tests/ssl-info-smoke.php`
Expected: PASS for the system assertions (the file contains only the system half at this point).

- [ ] **Step 6: Commit**

```bash
git add app/Services/SslManager.php themes/default/views/system/ssl.php themes/default/views/partials/certificate-info.php tests/ssl-info-smoke.php
git commit -m "feat(ssl): show certificate metadata on the system SSL page"
```

---

### Task 5: Tenant SSL page shows certificate info

**Files:**
- Modify: `app/Services/TenantSslManager.php:28-35`
- Modify: `themes/default/views/tenants/ssl.php:6-9`
- Modify: `tests/ssl-info-smoke.php`

**Interfaces:**
- Consumes: `CertificateInspector::inspect()` (Task 3), partial `certificate-info.php` (Task 4).
- Produces: `TenantSslManager::publicState()` sets `certificate_present`, `certificate_domain`, `certificate_issuer`, `certificate_not_before`, `certificate_expiry`, `certificate_days_left`, promotes `status` to `active`, and falls back `issued_at` to notBefore.

- [ ] **Step 1: Append the tenant half to the smoke test**

Add to `tests/ssl-info-smoke.php` (before the cleanup lines):

```php
$tid = $db->insert('tenants', ['name' => 'Tenant', 'context' => 'tenant', 'domain' => 'pbx.customer.example', 'contact_email' => 'admin@customer.example', 'enabled' => 1]);
$tenant = (new App\Services\TenantSslManager($tid))->publicState();
if (($tenant['status'] ?? '') !== 'active'
    || ($tenant['certificate_days_left'] ?? null) !== -5
    || ($tenant['certificate_expiry'] ?? '') !== '2026-11-30T00:00:00Z') {
    throw new RuntimeException('Tenant SSL certificate info was not merged.');
}
$partial = file_get_contents(BASE_PATH . '/themes/default/views/partials/certificate-info.php');
if (!str_contains($partial, 'Expired')) {
    throw new RuntimeException('Certificate info partial does not flag expired certificates.');
}
```

(the view checks for both pages stay in the test as written above)

- [ ] **Step 2: Run it to verify it fails**

Run: `php tests/ssl-info-smoke.php`
Expected: FAIL - `Tenant SSL certificate info was not merged.`

- [ ] **Step 3: Merge the info in `TenantSslManager::publicState()`**

After `$state['helper_ready'] = ...`:

```php
$domain = strtolower((string) ($this->tenant['domain'] ?? ''));
$info = $domain !== '' ? (new CertificateInspector())->inspect($domain) : [];
if ($info !== []) {
    $state['certificate_present']   = true;
    $state['certificate_domain']    = $domain;
    $state['certificate_issuer']    = $info['issuer'] ?? null;
    $state['certificate_not_before'] = $info['not_before'] ?? null;
    $state['certificate_expiry']    = $info['not_after'] ?? null;
    $state['certificate_days_left'] = $info['days_left'] ?? null;
    if (empty($state['status']) || $state['status'] === 'not_configured') { $state['status'] = 'active'; }
    if (empty($state['issued_at']) && !empty($info['not_before'])) { $state['issued_at'] = $info['not_before']; }
}
```

- [ ] **Step 4: Render it on the tenant page**

In `themes/default/views/tenants/ssl.php`, right after the status card:

```php
<?php if (!empty($ssl['certificate_present'])): ?>
<div class="card mb-3">
    <div class="card-head"><h2>Installed certificate</h2><span class="badge green"><span class="dot"></span>Active</span></div>
    <div class="card-body">
        <p class="muted mt-0">Certificate served by Nginx for <strong><?= e($ssl['certificate_domain']) ?></strong>.</p>
        <?php require dirname(__DIR__) . '/partials/certificate-info.php'; ?>
    </div>
</div>
<?php endif; ?>
```

- [ ] **Step 5: Run the test to verify it passes**

Run: `php tests/ssl-info-smoke.php`
Expected: `SSL info smoke checks passed.`

- [ ] **Step 6: Commit**

```bash
git add app/Services/TenantSslManager.php themes/default/views/tenants/ssl.php tests/ssl-info-smoke.php
git commit -m "feat(ssl): show certificate metadata on the tenant SSL page"
```

---

### Task 6: Full verification and patch

**Files:**
- Verify: every file above.
- Produce: `asterisk-panel-ssl-inspect.patch` (repo root, untracked).

- [ ] **Step 1: Syntax checks**

```bash
bash -n scripts/acme-dns-ssl-helper.sh
bash -n scripts/install-web-ssl-helper.sh
bash -n tests/ssl-inspect-smoke.sh
php -l app/Services/CertificateInspector.php
php -l app/Services/SslManager.php
php -l app/Services/TenantSslManager.php
php -l themes/default/views/system/ssl.php
php -l themes/default/views/tenants/ssl.php
php -l themes/default/views/partials/certificate-info.php
php -l tests/certificate-inspector-smoke.php
php -l tests/ssl-info-smoke.php
```
Expected: `No syntax errors detected` for every PHP file; bash prints nothing.

- [ ] **Step 2: Run all tests**

```bash
bash tests/ssl-inspect-smoke.sh
php tests/certificate-inspector-smoke.php
php tests/ssl-info-smoke.php
php tests/tenant-ssl-smoke.php
```
Expected: each prints its "checks passed" line and exits 0.
If PHP is not available locally: install it (`brew install php`) only with the user's approval, or run the same commands on the Ubuntu server.

- [ ] **Step 3: Produce the patch**

```bash
git add -A
git diff --cached > asterisk-panel-ssl-inspect.patch
```
Expected: patch contains the helper, installer, two managers, two views, the partial, the spec/plan docs and the tests.
