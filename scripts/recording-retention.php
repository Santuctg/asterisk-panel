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
 * One sweep over every enabled tenant. Prints one summary line per
 * tenant with a retention setting, then an overall total.
 *
 * @return int exit status (0 = success)
 */
function recording_retention_main(): int
{
    $db = App\Core\App::getInstance()->db();
    $dir = rtrim((string) config('asterisk.recording_dir', '/var/spool/asterisk/monitor/asterisk-panel'), '/');
    if (!is_dir($dir)) { mkdir($dir, 0777, true); }

    $total = 0;
    foreach ($db->all('SELECT id, name FROM tenants WHERE enabled = 1 ORDER BY id') as $tenant) {
        $tid = (int) $tenant['id'];
        $days = RecordingRetention::daysFor($db, $tid);
        if ($days === null) { continue; }   // keep forever

        // Cutoff in the CDR timezone (UTC), never the PHP default tz.
        $cutoff = gmdate('Y-m-d H:i:s', time() - $days * 86400);
        $deleted = $missing = 0;
        foreach ($db->all('SELECT calldate, userfield FROM cdr WHERE tenant_id = ? AND userfield IS NOT NULL', [$tid]) as $row) {
            if ((string) ($row['calldate'] ?? '') >= $cutoff) { continue; }
            foreach (RecordingFiles::candidates((string) ($row['userfield'] ?? '')) as $file) {
                if (is_file($file['path'])) {
                    if (@unlink($file['path'])) { $deleted++; } else { $missing++; }
                } else { $missing++; }
            }
        }
        $total += $deleted;
        echo "retention: tenant {$tid} ({$tenant['name']}): {$deleted} recording(s) deleted, {$missing} already gone\n";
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
