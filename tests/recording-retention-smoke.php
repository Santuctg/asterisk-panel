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