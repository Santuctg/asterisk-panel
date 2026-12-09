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

$set(null, '7'); // global default
$set($ta, '30'); // tenant A overrides

$check(\App\Services\RecordingRetention::daysFor($db, $ta) === 30, 'tenant setting overrides the global default');
$check(\App\Services\RecordingRetention::daysFor($db, $tc) === 7, 'tenant without its own setting inherits the global default');
$set(null, '');
$check(\App\Services\RecordingRetention::daysFor($db, $tc) === null, 'empty global value means keep forever');
$set(null, '45'); // value outside the allow-list (corrupt/legacy row)
$check(\App\Services\RecordingRetention::daysFor($db, $tc) === null, 'stored value outside the allow-list is treated as keep forever');
$check(\App\Services\RecordingRetention::ALLOWED_DAYS === ['', '7', '15', '30', '60', '90', '180', '365'],
    'allow-list matches the spec exactly');
$check(\App\Services\RecordingRetention::SETTING_KEY === 'recording_retention_days', 'setting key matches the spec');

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

require BASE_PATH . '/scripts/recording-retention.php';   // defines the function only (CLI guard is false)

$dir = rtrim((string) getenv('ASTERISK_RECORDING_DIR'), '/');
if (!is_dir($dir)) { mkdir($dir, 0777, true); } // fixture dir for the recording files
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
$addCdr($tb, $old,    'recording:keep-forever'); // inherits global 7 in sweep 1

date_default_timezone_set('Asia/Dhaka');           // sweep must ignore PHP's default tz
$status = recording_retention_main();
date_default_timezone_set('UTC');

$check($status === 0, 'sweep exits successfully');
$check(!is_file($dir . '/old-a.wav') && !is_file($dir . '/old-a.ogg'),
    'recording past the tenant retention is deleted in both formats');
$check(is_file($dir . '/new-a.wav'), 'recording inside the retention window is kept');
$check(!is_file($dir . '/old-c.wav'), 'tenant without its own row expires recordings by the global default');
$check(!is_file($dir . '/keep-forever.wav'), 'tenant inheriting the global default expires its old recording');
$check(is_file($canary), 'hostile marker cannot delete files outside the recording dir');
$check((int) $db->scalar('SELECT COUNT(*) FROM cdr') === 6, 'call history rows are never deleted');
$check((int) $db->scalar("SELECT COUNT(*) FROM cdr WHERE userfield = 'recording:ghost'") === 1,
    'expired marker with a missing file is tolerated');

// Second sweep: with the global default emptied nothing is expired anywhere.
$set(null, '');
file_put_contents($dir . '/keep-forever.wav', 'x'); // recreate on B's surviving CDR row
$second = recording_retention_main();
$check($second === 0 && is_file($dir . '/keep-forever.wav'),
    'no effective retention setting keeps every recording');

$view = file_get_contents(BASE_PATH . '/themes/default/views/system/settings.php');
$check(str_contains($view, "field_select('recording_retention_days'"), 'settings form exposes the retention field');
$check(str_contains($view, "'' => 'Keep forever'"), 'retention field offers keep forever as the default');
foreach (array_slice(\App\Services\RecordingRetention::ALLOWED_DAYS, 1) as $days) {
    $check(str_contains($view, "'{$days}' => '{$days} days'"), "retention field offers {$days} days");
}

// The Task-1 '45' fixture row must go first, or "never reaches storage"
// would count that row instead of anything saveSettings writes.
$db->run('DELETE FROM settings WHERE `key` = ? AND value = ?',
    [\App\Services\RecordingRetention::SETTING_KEY, '45']);

$sys = new App\Controllers\SystemController();
$rejected = $sys->saveSettings(new App\Core\Request('POST', '/system/settings', [], [
    'panel_name' => 'Smoke Panel', 'recording_retention_days' => '45',
]));
$check(($rejected->headers()['Location'] ?? '') === '/system/settings',
    'invalid retention value is rejected with a redirect');
$check((int) $db->scalar('SELECT COUNT(*) FROM settings WHERE `key` = ? AND value = ?',
        [\App\Services\RecordingRetention::SETTING_KEY, '45']) === 0,
    'rejected retention value never reaches storage');

// Tenant A still carries its own '30' row from Task 1 — drop it, so the
// final assertion proves saveSettings writes the value (not the fixture).
// The newest global row is the Task-3 sweep's keep-forever (''), so the
// baseline is null until a real value is saved.
$db->run('DELETE FROM settings WHERE `key` = ? AND tenant_id = ?',
    [\App\Services\RecordingRetention::SETTING_KEY, $ta]);
$check(\App\Services\RecordingRetention::daysFor($db, $ta) === null,
    'tenant A falls back to the keep-forever global default once its own row is removed');
$sys->saveSettings(new App\Core\Request('POST', '/system/settings', [], [
    'panel_name' => 'Smoke Panel', 'recording_retention_days' => '30',
]));
$check(\App\Services\RecordingRetention::daysFor($db, $ta) === 30
    && (int) $db->scalar('SELECT COUNT(*) FROM settings WHERE `key` = ? AND tenant_id = ?',
        [\App\Services\RecordingRetention::SETTING_KEY, $ta]) === 1,
    'valid retention value is saved for the active tenant');