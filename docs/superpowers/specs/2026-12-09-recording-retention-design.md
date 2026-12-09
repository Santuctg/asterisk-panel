# Per-tenant call recording retention

Date: 2026-12-09
Size: small change

## Intent

Recordings currently accumulate forever — nothing in the panel ever deletes
them. Each tenant gets a **"Keep recordings for N days"** setting; a daily
server cron deletes the expired recording files automatically. Call history
rows are never touched.

## Goals

- Per-tenant retention, settable in tenant settings beside the existing
  "Automatic call recording" controls.
- Automatic daily cleanup via a dedicated cron script (approach 1, chosen by
  the user) — runs whether or not anyone opens the panel.
- Safe deletion: only files inside the managed recording directory,
  basename-validated (no traversal), never CDR rows.
- Default is **keep forever**: deploying this must not delete anything until
  a tenant explicitly sets a value.

## Non-goals

- Deleting CDR / call-history rows (the row stays; the Play button disappears
  on its own because availability is checked by file existence).
- Voicemail or other spool cleanup.
- Orphan files with no CDR marker (the `recording:` marker is set in the
  dialplan before MixMonitor starts, so orphans are rare).
- Per-route retention overrides.

## Approaches considered

1. **Dedicated cron script + crontab line** — chosen. Independent of panel
   usage and of the CDR importer; failure is visible in its own log line.
2. Piggyback inside `import-cdr.php` — rejected: retention would die with the
   importer and two unrelated jobs get tangled.
3. Panel-side throttled sweep — rejected: recordings only clear while
   somebody is using the panel.

## Decisions

- **Storage:** `settings` key `recording_retention_days`, saved per tenant
  (`tenant_id`), exactly like `recording_mode`. The existing load order (tenant
  row overrides global `NULL`-tenant row) gives every tenant its own value
  with a global fallback for free.
- **UI:** one select in the "Automatic call recording" card of
  `themes/default/views/system/settings.php`:
  `Keep forever (default) / 7 / 15 / 30 / 60 / 90 / 180 / 365 days`.
- **Validation:** `saveSettings` accepts only `''` or one of those integers;
  anything else is rejected with a flash error (same pattern as
  `recording_mode`).
- **What is deleted:** the audio file only — both `.wav` and `.ogg`
  candidates for the marker. The CDR row is never modified.
- **Age basis:** `cdr.calldate` older than N days, compared against a cutoff
  in the CDR storage timezone (`asterisk.cdr_timezone`, UTC on this server).
- **Scope:** every tenant that has a setting resolved (tenant row, else
  global row, else forever). Disabled tenants are included — their recordings
  should expire too.

## How it works

1. **Settings field** — add the select to the recording card; add
   `recording_retention_days` to the `$keys` whitelist and validate it in
   `SystemController::saveSettings`.
2. **`scripts/recording-retention.php`** — bootstrap like `import-cdr.php`,
   then for each tenant:
   - resolve retention (`settings` row → global row → skip);
   - `SELECT id, userfield FROM cdr WHERE tenant_id = ? AND calldate < ?
     AND userfield LIKE 'recording:%'`;
   - for each marker, resolve candidates with the same rules as
     `CdrController::recordingCandidates()` (managed dir from
     `asterisk.recording_dir` / `ASTERISK_RECORDING_DIR`, basename regex,
     no `..`), unlink what exists, skip what doesn't;
   - print a one-line summary per run: `retention: tenant <id>: N
     recording(s) deleted, M already gone`.
3. **Cron** — daily line documented in `docs/asterisk-setup.md` beside the
   existing import-cdr cron, and in the script header:
   `15 3 * * * /usr/bin/php /opt/asterisk-panel/scripts/recording-retention.php`
4. **Deployment** — one crontab line added on the server (run as root); no
   panel restart needed.

## Tests

New `tests/recording-retention-smoke.php` (temp dir via
`ASTERISK_RECORDING_DIR`):

- tenant with `recording_retention_days = 30`: an old marked recording is
  deleted, a recent one is kept, **both CDR rows remain**;
- tenant with no setting (global default empty): nothing is deleted;
- missing file for an expired marker: counted, no error;
- hostile basename (`../x`): rejected, nothing outside the dir touched;
- settings save rejects a bogus retention value.

Full suite stays green.

## Open items

None — small change; the builder may settle minor wording/logging details.
