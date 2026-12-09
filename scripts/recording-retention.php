#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Call recording retention sweep.
 *
 * Deletes only the audio files of call records older than each tenant's
 * retention window (RecordingRetention::SETTING_KEY). CDR/call-history
 * rows are never touched — expired records simply lose their Play button
 * (the file-existence check). A tenant with no effective setting keeps
 * recordings forever, so a fresh install deletes nothing.
 *
 * Run from the repository root, e.g. from cron:
 *   15 3 * * * /usr/bin/php /opt/asterisk-panel/scripts/recording-retention.php
 * Returns 0 on success.
 */

use App\Services\RecordingFiles;
use App\Services\RecordingRetention;

/**
 * One sweep over every tenant — disabled tenants are included, their
 * recordings should expire too. Prints one summary line per tenant with
 * a retention setting, then an overall total.
 *
 * @return int exit status (0 = success)
 */
function recording_retention_main(): int
{
    $db = App\Core\App::getInstance()->db();
    $dir = rtrim((string) config('asterisk.recording_dir', '/var/spool/asterisk/monitor/asterisk-panel'), '/');

    $total = 0;
    foreach ($db->all('SELECT id, name FROM tenants ORDER BY id') as $tenant) {
        $tid = (int) $tenant['id'];
        $days = RecordingRetention::daysFor($db, $tid);
        if ($days === null) { continue; }   // keep forever

        try {
            // Cutoff in the CDR storage timezone — never PHP's default tz.
            $cutoff = (new \DateTimeImmutable('now', new \DateTimeZone((string) config('asterisk.cdr_timezone', 'UTC'))))
                ->modify("-{$days} days")->format('Y-m-d H:i:s');
            $deleted = $missing = 0;
            // SQL-side age/marker filters keep the scan bounded; PHP then fails
            // safe on rows without a well-formed timestamp (keep the file).
            $rows = $db->all(
                "SELECT calldate, userfield FROM cdr
                  WHERE tenant_id = ? AND calldate <> '' AND calldate < ?
                    AND userfield LIKE 'recording:%'",
                [$tid, $cutoff]
            );
            foreach ($rows as $row) {
                if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) ($row['calldate'] ?? ''))) { continue; }
                foreach (RecordingFiles::candidates((string) ($row['userfield'] ?? '')) as $file) {
                    if (is_file($file['path'])) {
                        if (@unlink($file['path'])) { $deleted++; } else { $missing++; }
                    } else { $missing++; }
                }
            }
            $total += $deleted;
            echo "retention: tenant {$tid} ({$tenant['name']}): {$deleted} recording(s) deleted, {$missing} already gone\n";
        } catch (\Throwable $e) {
            // One tenant must never abort the sweep for the others.
            fwrite(STDERR, "retention: tenant {$tid} ({$tenant['name']}): failed: {$e->getMessage()}\n");
        }
    }
    echo "retention: done, {$total} recording(s) deleted\n";
    return 0;
}

// CLI entry point: boot the app only when run directly, so tests can
// require this file for the function without triggering a bootstrap.
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    define('BASE_PATH', dirname(__DIR__));
    define('PUBLIC_PATH', BASE_PATH . '/public');
    require BASE_PATH . '/app/bootstrap.php';
    App\Core\App::getInstance()->boot();
    exit(recording_retention_main());
}
