<?php
declare(strict_types=1);
define('BASE_PATH', dirname(__DIR__));
define('PUBLIC_PATH', BASE_PATH . '/public');
$tmp = sys_get_temp_dir() . '/backup-smoke-' . getmypid();
foreach (['backups', 'storage/acme', 'storage/provision', 'asterisk', 'recordings'] as $dir) { @mkdir("$tmp/$dir", 0770, true); }
$dbFile = "$tmp/panel.sqlite";
putenv('DB_DRIVER=sqlite'); putenv("DB_NAME=$dbFile");
require BASE_PATH . '/app/bootstrap.php';
$app = App\Core\App::getInstance(); $app->boot(); $db = $app->db();
foreach (require BASE_PATH . '/resources/config/schema.php' as $sql) { $db->exec($sql); }
$db->insert('tenants', ['name' => 'Original', 'context' => 'original', 'enabled' => 1]);
file_put_contents("$tmp/storage/acme/credentials.json", '{"a":1}');
file_put_contents("$tmp/asterisk/dialplan.conf", "[ctx]\n");

$service = new App\Services\BackupService([
    'backup_dir' => "$tmp/backups",
    'storage_dir' => "$tmp/storage",
    'db_file' => $dbFile,
    'asterisk_dir' => "$tmp/asterisk",
    'recording_dir' => "$tmp/recordings",
]);

$created = $service->create(['include_asterisk' => true]);
if (!is_file("$tmp/backups/" . $created['name'])) {
    throw new RuntimeException('Backup archive was not created.');
}
$list = $service->list();
if (count($list) !== 1 || ($list[0]['version'] ?? '') !== config('app.version')) {
    throw new RuntimeException('Backup manifest was not listed.');
}
$entries = (string) shell_exec('tar -tzf ' . escapeshellarg("$tmp/backups/" . $created['name']));
foreach (['manifest.json', 'database.sqlite', 'storage/acme/credentials.json', 'asterisk/dialplan.conf'] as $entry) {
    if (!str_contains($entries, $entry)) {
        throw new RuntimeException("Backup is missing {$entry}.");
    }
}

// Mutate live state, then restore it.
$db->insert('tenants', ['name' => 'Later', 'context' => 'later', 'enabled' => 1]);
file_put_contents("$tmp/storage/acme/extra.json", '{"b":2}');
$result = $service->restore($created['name']);
$fresh = new PDO('sqlite:' . $dbFile);
if ((int) $fresh->query("SELECT COUNT(*) FROM tenants WHERE context = 'later'")->fetchColumn() !== 0) {
    throw new RuntimeException('Restore did not roll the database back.');
}
if (is_file("$tmp/storage/acme/extra.json")) {
    throw new RuntimeException('Restore did not replace storage.');
}
if (($result['pre_restore_backup'] ?? '') === '' || !is_file("$tmp/backups/" . $result['pre_restore_backup'])) {
    throw new RuntimeException('Restore did not create a pre-restore backup.');
}
if (count($service->list()) < 2) {
    throw new RuntimeException('Pre-restore backup is not listed.');
}

// Unsafe names never resolve to a path.
foreach (['../evil.tar.gz', 'a/b.tar.gz', '..', 'x.txt'] as $bad) {
    try {
        $service->pathFor($bad);
        throw new RuntimeException('Accepted unsafe backup name: ' . $bad);
    } catch (InvalidArgumentException) {
    }
}

// Archives without a manifest are rejected.
file_put_contents("$tmp/evil.txt", 'x');
shell_exec('cd ' . escapeshellarg($tmp) . ' && tar -czf backups/evil.tar.gz evil.txt');
try {
    $service->restore('evil.tar.gz');
    throw new RuntimeException('Restore accepted an archive without a manifest.');
} catch (RuntimeException $e) {
    if (str_contains($e->getMessage(), 'Restore accepted')) { throw $e; }
}

// Path traversal inside an archive is rejected before extraction.
$traversal = "$tmp/backups/traversal.tar.gz";
shell_exec('python3 -c ' . escapeshellarg(
    'import tarfile; t = tarfile.open("' . $traversal . '", "w:gz"); '
    . 'info = tarfile.TarInfo("../escape.txt"); data = b"x"; info.size = len(data); '
    . 't.addfile(info, __import__("io").BytesIO(data)); t.close()'
));
try {
    $service->restore('traversal.tar.gz');
    throw new RuntimeException('Restore accepted a path-traversal archive.');
} catch (RuntimeException $e) {
    if (str_contains($e->getMessage(), 'Restore accepted')) { throw $e; }
}
if (is_file("$tmp/escape.txt") || is_file(dirname($tmp) . '/escape.txt')) {
    throw new RuntimeException('Restore extracted a file outside the staging directory.');
}

$routes = file_get_contents(BASE_PATH . '/resources/routes.php');
foreach (['/system/backup', '/system/backup/download', '/system/backup/restore', '/system/backup/upload', '/system/backup/delete'] as $route) {
    if (!str_contains($routes, $route)) {
        throw new RuntimeException("Missing backup route: {$route}");
    }
}
$nav = file_get_contents(BASE_PATH . '/themes/default/layouts/app.php');
if (!str_contains($nav, "'/system/backup'")) {
    throw new RuntimeException('Backup page is not linked in the navigation.');
}
foreach (['app/Controllers/BackupController.php', 'themes/default/views/system/backup.php', 'scripts/backup.php', 'scripts/restore.php'] as $file) {
    if (!is_file(BASE_PATH . '/' . $file)) {
        throw new RuntimeException("Missing backup file: {$file}");
    }
}

echo "Backup and restore smoke checks passed.\n";
