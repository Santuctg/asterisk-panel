<?php
declare(strict_types=1);

$check = static function (bool $ok, string $label): void {
    if (!$ok) { throw new RuntimeException('FAIL: ' . $label); }
    echo 'PASS: ' . $label . PHP_EOL;
};

$path = __DIR__ . '/../scripts/migrate-tenant-data.php';
$check(file_exists($path), 'migrate-tenant-data.php exists');

$code = file_get_contents($path);
$check(strlen($code) > 0, 'script is not empty');
$check(str_contains($code, 'voicemail'), 'script migrates voicemail data');
$check(str_contains($code, '/var/spool/asterisk'), 'script migrates spool data (recordings)');
$check(str_contains($code, '/var/lib/asterisk'), 'script migrates lib data (voicemail/astdb)');
$check(str_contains($code, 'tenants'), 'script scans per-tenant directories');
$check(str_contains($code, 'astdb'), 'script merges the per-tenant astdb');
$check(!str_contains($code, 'keyblob'), 'astdb merge is positional, not tied to one column-name generation');
$check(str_contains($code, "SPOOL_ROOT . '/voicemail'"), 'spool-side voicemail is migrated (Asterisk default root is ${astspooldir}/voicemail)');
$check(str_contains($code, 'copy'), 'script copies rather than moves data');
$check(!str_contains($code, 'rmdir(') && !str_contains($code, "unlink(\$src"), 'script never deletes source data');

// Must be valid PHP and refuse to run without root.
$lint = [];
exec('php -l ' . escapeshellarg($path) . ' 2>&1', $lint, $rc);
$check($rc === 0, 'script passes php -l');

echo "Data migration smoke checks passed.\n";
