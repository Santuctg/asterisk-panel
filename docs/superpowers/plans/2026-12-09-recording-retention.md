# Per-tenant Call Recording Retention Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Each tenant gets a "Keep recordings for N days" setting; a daily cron script deletes expired recording audio files while call-history rows are never touched.

**Architecture:** A tiny `RecordingRetention` service owns the setting key, allowed values, and per-tenant day resolution (tenant row overrides global row). The existing private `CdrController::recordingCandidates()` path-resolution logic is extracted to a shared `RecordingFiles` service so the new CLI script and the controller use identical safety rules. A standalone `scripts/recording-retention.php` (same bootstrap/guard pattern as `transcode-recording.php`) sweeps expired markers daily from cron. The setting is one `field_select` in the existing "Automatic call recording" card, validated in `saveSettings` against the service's allow-list.

**Tech Stack:** PHP 8.5, SQLite/MySQL via the panel's `App\Core\Database`, plain cron, existing smoke-test style (`tests/*-smoke.php`, `$check` closures).

**Spec:** `docs/superpowers/specs/2026-12-09-recording-retention-design.md`

## Global Constraints

- Allowed retention values, exactly: `''` (keep forever), `7`, `15`, `30`, `60`, `90`, `180`, `365` — single source of truth is `RecordingRetention::ALLOWED_DAYS`.
- Default is **keep forever**: with no setting row (or an empty/invalid stored value) nothing may ever be deleted.
- Deletion is **audio files only** (`.wav` + `.ogg` candidates); CDR rows are never inserted, updated, or deleted by this feature.
- Recording dir comes from `config('asterisk.recording_dir')` (env `ASTERISK_RECORDING_DIR`); never resolve paths outside it; reject markers failing the existing basename rules (no `/`, no `..`).
- Cutoff compares `cdr.calldate` in the **CDR storage timezone** (`config('asterisk.cdr_timezone')`, UTC on this server) — never PHP's default timezone (settings save changes PHP's default to the tenant timezone).
- PHP 8.5: deprecations escalate to exceptions; never call `ReflectionMethod::setAccessible()`.
- Repo release invariant: every push to `main` is an atomic version bump + tag; `update-helper.sh` refuses when `origin/main` ≠ tag for the version in `app.php`.
- Test commands: single file `php tests/recording-retention-smoke.php`; full suite `for f in tests/*.php; do php "$f" || echo "FAILED $f"; done`.

## Review Focus

1. **CDR rows must survive the sweep** — a user sets 30 days, the recording vanishes but the call stays in history with no Play button. → Task 3 asserts `COUNT(*) FROM cdr` is unchanged after `recording_retention_main()`.
2. **No setting = no deletion** — upgrading must not delete a single file until a tenant opts in. → Task 1 asserts `daysFor() === null` for empty/invalid/absent values; Task 3 asserts a no-setting tenant's old file survives the sweep.
3. **Tenant value overrides global, global is the fallback** — tenant A on 30 days must not be shorted by a global 7, tenant C with no row must inherit 7. → Task 1 asserts both directions directly; Task 3 repeats them end-to-end (40-day file kept for A, 10-day file deleted for C).
4. **Hostile markers cannot escape the recording dir** — `userfield = 'recording:../evil'` must delete nothing outside `ASTERISK_RECORDING_DIR`. → Task 2 asserts `candidates()` returns `[]` for traversal markers; Task 3 places a canary file in the parent dir and asserts it survives.
5. **Cutoff ignores PHP's default timezone** — `saveSettings` calls `date_default_timezone_set('Asia/Dhaka')`; a Dhaka-day drift could delete recordings a day early/late. → Task 3 runs the sweep under `date_default_timezone_set('Asia/Dhaka')` and expects the exact same keep/delete outcome.

---

### Task 1: Spec/plan committed + `RecordingRetention` service

**Files:**
- Create: `app/Services/RecordingRetention.php`
- Create: `tests/recording-retention-smoke.php`
- Commit: `docs/superpowers/specs/2026-12-09-recording-retention-design.md`, `docs/superpowers/plans/2026-12-09-recording-retention.md`

**Interfaces:**
- Produces (relied on by Tasks 2–4):
  - `RecordingRetention::SETTING_KEY: string` = `'recording_retention_days'`
  - `RecordingRetention::ALLOWED_DAYS: array<string>` = `['', '7', '15', '30', '60', '90', '180', '365']`
  - `RecordingRetention::daysFor(\App\Core\Database $db, int $tenantId): ?int` — days to keep, or `null` = keep forever.

- [ ] **Step 1: Write the failing test**

Create `tests/recording-retention-smoke.php`:

```php
<?php
declare(strict_types=1);
define('BASE_PATH', dirname(__DIR__));
define('PUBLIC_PATH', BASE_PATH . '/public');
putenv('DB_DRIVER=sqlite'); putenv('DB_NAME=:memory:');
putenv('ASTERISK_RECORDING_DIR=' . sys_get_temp_dir() . '/recording-retention-' . uniqid('', true));
require BASE_PATH . '/app/bootstrap.php';
$app = App\Core\App::getInstance(); $app->boot(); $db = $app->db();
foreach (require BASE_PATH . '/resources/config/schema.php' as $sql) { $db->exec($sql); }

$check = static function (bool $ok, string $label): void {
    if (!$ok) { throw new RuntimeException('FAIL: ' . $label); }
    echo 'PASS: ' . $label . PHP_EOL;
};

$ta = $db->insert('tenants', ['name' => 'A', 'context' => 'ctx_a', 'enabled' => 1]);
$tc = $db->insert('tenants', ['name' => 'C', 'context' => 'ctx_c', 'enabled' => 1]);
$set = static function (?int $tid, string $value) use ($db): void {
    $db->run('INSERT INTO settings (tenant_id, `key`, value, created_at) VALUES (?, ?, ?, ?)',
        [$tid, \App\Services\RecordingRetention::SETTING_KEY, $value, date('Y-m-d H:i:s')]);
};

$set(null, '7');            // global default
$set($ta, '30');            // tenant A overrides

$check(\App\Services\RecordingRetention::daysFor($db, $ta) === 30, 'tenant setting overrides the global default');
$check(\App\Services\RecordingRetention::daysFor($db, $tc) === 7, 'tenant without its own setting inherits the global default');
$set(null, '');
$check(\App\Services\RecordingRetention::daysFor($db, $tc) === null, 'empty global value means keep forever');
$set(null, '45');           // value outside the allow-list (corrupt/legacy row)
$check(\App\Services\RecordingRetention::daysFor($db, $tc) === null, 'stored value outside the allow-list is treated as keep forever');
$check(\App\Services\RecordingRetention::ALLOWED_DAYS === ['', '7', '15', '30', '60', '90', '180', '365'],
    'allow-list matches the spec exactly');
$check(\App\Services\RecordingRetention::SETTING_KEY === 'recording_retention_days', 'setting key matches the spec');
```

- [ ] **Step 2: Run to verify it fails**

Run: `php tests/recording-retention-smoke.php`
Expected: fatal `Class "App\Services\RecordingRetention" not found`.

- [ ] **Step 3: Implement `app/Services/RecordingRetention.php`**

Final class, no constructor. `daysFor()` runs exactly:

```sql
SELECT value FROM settings
 WHERE `key` = ? AND (tenant_id = ? OR tenant_id IS NULL)
 ORDER BY CASE WHEN tenant_id IS NULL THEN 1 ELSE 0 END, id DESC
 LIMIT 1
```

(tenant rows sort first, newest wins; a missing row or a value not in `ALLOWED_DAYS` returns `null`; otherwise `(int) $value`.) Wrap the query in try/catch `Throwable` returning `null` so a missing `settings` table can never crash a caller.

- [ ] **Step 4: Run to verify it passes**

Run: `php tests/recording-retention-smoke.php`
Expected: 7 PASS lines, exit 0.

- [ ] **Step 5: Commit**

```bash
git add docs/superpowers/specs/2026-12-09-recording-retention-design.md docs/superpowers/plans/2026-12-09-recording-retention.md app/Services/RecordingRetention.php tests/recording-retention-smoke.php
git commit -m "feat(retention): per-tenant recording retention setting service"
```

---

### Task 2: Extract `RecordingFiles::candidates()` (shared path safety)

**Files:**
- Create: `app/Services/RecordingFiles.php`
- Modify: `app/Controllers/CdrController.php` (private `recordingCandidates()`, ~line 221)
- Test: append to `tests/recording-retention-smoke.php`

**Interfaces:**
- Consumes: `config('asterisk.recording_dir')`
- Produces (relied on by Task 3):
  - `RecordingFiles::candidates(string $userfield): array<int, array{filename: string, path: string, mime: string, format: string}>` — returns `[]` for non-`recording:` markers, empty/traversal basenames, or unparseable names; otherwise `.ogg`+`.wav` pair for a bare basename, single `.wav` for an explicit `.wav` marker.

- [ ] **Step 1: Write the failing tests**

Append to `tests/recording-retention-smoke.php`:

```php
$dir = rtrim((string) getenv('ASTERISK_RECORDING_DIR'), '/');
$cands = App\Services\RecordingFiles::candidates('recording:abc-123');
$check(count($cands) === 2
    && $cands[0] === ['filename' => 'abc-123.ogg', 'path' => $dir . '/abc-123.ogg', 'mime' => 'audio/ogg', 'format' => 'OPUS']
    && $cands[1]['path'] === $dir . '/abc-123.wav',
    'bare markers resolve to ogg+wav inside the configured recording dir');
$check(count(App\Services\RecordingFiles::candidates('recording:abc.wav')) === 1
    && str_ends_with(App\Services\RecordingFiles::candidates('recording:abc.wav')[0]['path'], '/abc.wav'),
    'explicit .wav markers resolve to a single candidate');
$check(App\Services\RecordingFiles::candidates('recording:../evil') === []
    && App\Services\RecordingFiles::candidates('recording:') === []
    && App\Services\RecordingFiles::candidates('recording:a/b') === []
    && App\Services\RecordingFiles::candidates('other:marker') === [],
    'traversal, empty and foreign markers are rejected');
```

- [ ] **Step 2: Run to verify it fails**

Run: `php tests/recording-retention-smoke.php`
Expected: fatal `Class "App\Services\RecordingFiles" not found`.

- [ ] **Step 3: Implement extraction**

Create `app/Services/RecordingFiles.php` with `public static function candidates(string $userfield): array` containing the **moved body** of `CdrController::recordingCandidates()` verbatim (prefix check, `basename`/`..` guard, the two regex branches, `Config::get('asterisk.recording_dir', …)` dir join — copy, don't rewrite). Then reduce `CdrController::recordingCandidates()` to `return \App\Services\RecordingFiles::candidates($userfield);` keeping its docblock; add the `use App\Services\RecordingFiles;` import.

- [ ] **Step 4: Run to verify it passes + no regressions**

Run: `php tests/recording-retention-smoke.php && for f in tests/*.php; do php "$f" >/dev/null 2>&1 || echo "FAILED $f"; done`
Expected: smoke passes; no `FAILED` lines (CdrController playback/delete tests must stay green).

- [ ] **Step 5: Commit**

```bash
git add app/Services/RecordingFiles.php app/Controllers/CdrController.php tests/recording-retention-smoke.php
git commit -m "refactor(cdr): share recording path resolution with the retention sweep"
```

---

### Task 3: `scripts/recording-retention.php` sweep

**Files:**
- Create: `scripts/recording-retention.php`
- Test: append to `tests/recording-retention-smoke.php`

**Interfaces:**
- Consumes: `RecordingRetention::daysFor()`, `RecordingFiles::candidates()` (Tasks 1–2), bootstrap pattern from `scripts/transcode-recording.php` (function + `realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__` guard).
- Produces:
  - `recording_retention_main(): int` — one sweep, returns `0`; prints one `retention: tenant <id> (<name>): N recording(s) deleted, M already gone` line per tenant with a setting, then `retention: done, N recording(s) deleted`.

- [ ] **Step 1: Write the failing tests**

Append to `tests/recording-retention-smoke.php`:

```php
require BASE_PATH . '/scripts/recording-retention.php';   // defines the function only (CLI guard is false)

$dir = rtrim((string) getenv('ASTERISK_RECORDING_DIR'), '/');
$canary = dirname($dir) . '/canary-' . basename($dir) . '.wav';
foreach (['old-a.wav', 'old-a.ogg', 'new-a.wav', 'old-c.wav', 'keep-forever.wav'] as $f) {
    file_put_contents($dir . '/' . $f, 'x');
}
file_put_contents($canary, 'x');

$set(null, '7');   // global 7 days (tenant A keeps its '30' row from Task 1)
$old    = gmdate('Y-m-d H:i:s', time() - 40 * 86400);
$ten    = gmdate('Y-m-d H:i:s', time() - 10 * 86400);
$recent = gmdate('Y-m-d H:i:s', time() - 2 * 86400);
$addCdr = static function (int $tid, string $calldate, string $marker) use ($db): void {
    $db->insert('cdr', ['tenant_id' => $tid, 'calldate' => $calldate, 'src' => '100', 'dst' => '200',
        'disposition' => 'ANSWERED', 'billsec' => 30, 'userfield' => $marker]);
};
$addCdr($ta, $old,    'recording:old-a');
$addCdr($ta, $recent, 'recording:new-a');
$addCdr($ta, $old,    'recording:ghost');        // marker with no file on disk
$addCdr($ta, $old,    'recording:../evil');      // hostile marker
$addCdr($tc, $ten,    'recording:old-c');        // 10 days > global 7
$tb = $db->insert('tenants', ['name' => 'B', 'context' => 'ctx_b', 'enabled' => 1]);
$addCdr($tb, $old,    'recording:keep-forever'); // no setting anywhere for B

date_default_timezone_set('Asia/Dhaka');           // sweep must ignore PHP's default tz
$status = recording_retention_main();
date_default_timezone_set('UTC');

$check($status === 0, 'sweep exits successfully');
$check(!is_file($dir . '/old-a.wav') && !is_file($dir . '/old-a.ogg'),
    'recording past the tenant retention is deleted in both formats');
$check(is_file($dir . '/new-a.wav'), 'recording inside the retention window is kept');
$check(is_file($dir . '/old-c.wav'), 'global 7-day default expires a 10-day-old recording');
$check(is_file($dir . '/keep-forever.wav'), 'tenant with no retention setting keeps everything');
$check(is_file($canary), 'hostile marker cannot delete files outside the recording dir');
$check((int) $db->scalar('SELECT COUNT(*) FROM cdr') === 7, 'call history rows are never deleted');
$check((int) $db->scalar("SELECT COUNT(*) FROM cdr WHERE userfield = 'recording:ghost'") === 1,
    'expired marker with a missing file is tolerated');
```

- [ ] **Step 2: Run to verify it fails**

Run: `php tests/recording-retention-smoke.php`
Expected: fatal `Call to undefined function recording_retention_main()`.

- [ ] **Step 3: Implement `scripts/recording-retention.php`**

Header docblock (usage, `recording_retention_days` semantics, and the cron line `15 3 * * * /usr/bin/php /opt/asterisk-panel/scripts/recording-retention.php`). Structure:

- `function recording_retention_main(): int`:
  - `$db = App::getInstance()->db();` (no `boot()` inside — the CLI guard boots; tests are already booted).
  - Cutoff timezone: `new DateTimeImmutable('now', new \DateTimeZone((string) config('asterisk.cdr_timezone', 'UTC')))->modify("-{$days} days")->format('Y-m-d H:i:s')`.
  - For each row of `SELECT id, name FROM tenants ORDER BY id`: `daysFor()` → `null` means skip; otherwise select `SELECT id, userfield FROM cdr WHERE tenant_id = ? AND calldate < ? AND userfield LIKE 'recording:%'`; for each row iterate `RecordingFiles::candidates()`, `@unlink` existing files counting deletions, count markers with no file as `already gone`.
  - Per-tenant `try/catch (Throwable)` → `fwrite(STDERR, …)` and continue (one tenant must never abort the sweep for the others).
  - Print the per-tenant and final summary lines from the Interfaces block; `return 0`.
- CLI guard exactly like `transcode-recording.php`, but the `define('BASE_PATH', …)` / `require bootstrap.php` / `App::getInstance()->boot()` / `exit(...)` all live **inside** the guard so `require`-ing the file from a test defines only the function.

- [ ] **Step 4: Run to verify it passes**

Run: `php tests/recording-retention-smoke.php`
Expected: all prior PASS lines plus the 7 new ones, exit 0.

- [ ] **Step 5: Commit**

```bash
git add scripts/recording-retention.php tests/recording-retention-smoke.php
git commit -m "feat(retention): daily cron script sweeps expired per-tenant recordings"
```

---

### Task 4: Settings field + save validation

**Files:**
- Modify: `themes/default/views/system/settings.php` (the `#call-recording` card, after the `recording_start` select, ~line 136)
- Modify: `app/Controllers/SystemController.php` `saveSettings()` (validation after the `recording_start` block ~line 316; `$keys` array ~line 357)
- Test: append to `tests/recording-retention-smoke.php`

**Interfaces:**
- Consumes: `RecordingRetention::SETTING_KEY`, `RecordingRetention::ALLOWED_DAYS` (Task 1).
- Produces: the form field `recording_retention_days`; `saveSettings` rejects values outside `ALLOWED_DAYS` with a flash error + redirect before anything is written, and persists valid values through the existing `$keys` loop.

- [ ] **Step 1: Write the failing tests**

Append to `tests/recording-retention-smoke.php`:

```php
$view = file_get_contents(BASE_PATH . '/themes/default/views/system/settings.php');
$check(str_contains($view, "field_select('recording_retention_days'"), 'settings form exposes the retention field');
$check(str_contains($view, "'' => 'Keep forever'"), 'retention field offers keep forever as the default');
foreach (array_slice(\App\Services\RecordingRetention::ALLOWED_DAYS, 1) as $days) {
    $check(str_contains($view, "'{$days}' => '{$days} days'"), "retention field offers {$days} days");
}

$sys = new App\Controllers\SystemController();
$rejected = $sys->saveSettings(new App\Core\Request('POST', '/system/settings', [], [
    'panel_name' => 'Smoke Panel', 'recording_retention_days' => '45',
]));
$check(($rejected->headers()['Location'] ?? '') === '/system/settings', 'invalid retention value is rejected with a redirect');
$check($db->scalar('SELECT COUNT(*) FROM settings WHERE `key` = ? AND value = ?',
        [\App\Services\RecordingRetention::SETTING_KEY, '45']) === 0,
    'rejected retention value never reaches storage');

$sys->saveSettings(new App\Core\Request('POST', '/system/settings', [], [
    'panel_name' => 'Smoke Panel', 'recording_retention_days' => '30',
]));
$check(\App\Services\RecordingRetention::daysFor($db, $ta) === 30, 'valid retention value is saved for the active tenant');
```

- [ ] **Step 2: Run to verify it fails**

Run: `php tests/recording-retention-smoke.php`
Expected: first FAIL line `settings form exposes the retention field`.

- [ ] **Step 3: Implement view + validation**

In the `#call-recording` card's `form-grid`, after the `recording_start` `field_select`:

```php
<?php echo field_select('recording_retention_days', 'Keep recordings for', [
    '' => 'Keep forever', '7' => '7 days', '15' => '15 days', '30' => '30 days',
    '60' => '60 days', '90' => '90 days', '180' => '180 days', '365' => '365 days',
], $s(\App\Services\RecordingRetention::SETTING_KEY, ''), [
    'span' => true,
    'hint' => 'Expired recording files are deleted automatically by the daily cleanup. Call history rows are kept.',
]); ?>
```

In `saveSettings`, immediately after the `recording_start` validation block:

```php
$retention = $request->str(\App\Services\RecordingRetention::SETTING_KEY, '');
if (!in_array($retention, \App\Services\RecordingRetention::ALLOWED_DAYS, true)) {
    Flash::error('The selected recording retention period is invalid.');
    return Response::redirect('/system/settings');
}
```

Add `\App\Services\RecordingRetention::SETTING_KEY` to the `$keys` array (after `'recording_start'`).

- [ ] **Step 4: Run to verify it passes**

Run: `php tests/recording-retention-smoke.php`
Expected: all PASS lines including the 11 new ones, exit 0.

- [ ] **Step 5: Commit**

```bash
git add themes/default/views/system/settings.php app/Controllers/SystemController.php tests/recording-retention-smoke.php
git commit -m "feat(settings): keep-recordings-for selector with allow-list validation"
```

---

### Task 5: Docs, full suite, atomic release v2.0.4

**Files:**
- Modify: `docs/asterisk-setup.md` (right after the import-cdr cron block, ~line 382)
- Modify: `resources/config/app.php:26` (`'version' => '2.0.4'`)
- Modify: `tests/release-version-smoke.php:10` (`$expected = '2.0.4';`)

**Interfaces:**
- Consumes: everything from Tasks 1–4.
- Produces: released `v2.0.4` where `origin/main` == tag == the commit carrying version `2.0.4`.

- [ ] **Step 1: Document the cron line**

After the import-cdr cron block in `docs/asterisk-setup.md`:

```markdown
Expired call recordings are removed daily according to each tenant's
"Keep recordings for" setting (Settings → Automatic call recording):

```cron
15 3 * * * /usr/bin/php /opt/asterisk-panel/scripts/recording-retention.php
```
```

- [ ] **Step 2: Run the full suite**

Run: `for f in tests/*.php; do php "$f" >/dev/null 2>&1 || echo "FAILED $f"; done`
Expected: no `FAILED` lines.

- [ ] **Step 3: Bump version to 2.0.4 in both pinned locations**

`resources/config/app.php` → `'version' => '2.0.4',`; `tests/release-version-smoke.php` → `$expected = '2.0.4';`. Re-run the release smoke: `php tests/release-version-smoke.php` → PASS.

- [ ] **Step 4: Atomic commit + tag + push (main must equal the tag)**

```bash
git add resources/config/app.php tests/release-version-smoke.php docs/asterisk-setup.md
git commit -m "release: v2.0.4 - per-tenant call recording retention"
git tag v2.0.4
git push <auth-url> main && git push <auth-url> v2.0.4
git ls-remote origin refs/heads/main refs/tags/v2.0.4   # both must print the same SHA
```

(`<auth-url>` = the PAT URL used for this session's pushes; the PAT is pending revocation — after this push, tell the user to revoke it.)

- [ ] **Step 5: Hand the user the server step**

Tell the user to run as root on the server (one line, then it's automatic):

```bash
(crontab -l 2>/dev/null; echo '15 3 * * * /usr/bin/php /opt/asterisk-panel/scripts/recording-retention.php') | crontab -
```

plus applying **v2.0.4** from the panel UI first (the script only exists on the server after the update pulls it).
