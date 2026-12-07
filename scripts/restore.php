#!/usr/bin/env php
<?php

declare(strict_types=1);

/** Restore a panel backup from the command line (run as root for recordings). */

define('BASE_PATH', dirname(__DIR__));
define('PUBLIC_PATH', BASE_PATH . '/public');
require BASE_PATH . '/app/bootstrap.php';

$app = App\Core\App::getInstance();
$app->boot();

$file = '';
$force = false;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--force') {
        $force = true;
    } elseif ($arg === '-h' || $arg === '--help') {
        echo "Usage: php scripts/restore.php ARCHIVE.tar.gz [--force]\n";
        exit(0);
    } elseif ($file === '') {
        $file = $arg;
    } else {
        fwrite(STDERR, "Unexpected argument: {$arg}\n");
        exit(2);
    }
}
if ($file === '') {
    fwrite(STDERR, "Usage: php scripts/restore.php ARCHIVE.tar.gz [--force]\n");
    exit(2);
}
if (!is_file($file)) {
    fwrite(STDERR, "Archive not found: {$file}\n");
    exit(1);
}

try {
    $service = new App\Services\BackupService();
    $name = basename($file);
    $target = $service->pathFor($name);
    if (realpath($file) !== realpath($target)) {
        if (!copy($file, $target)) {
            throw new RuntimeException('Unable to copy the archive into the backup directory.');
        }
        chmod($target, 0600);
    }
    $result = $service->restore($name, ['force' => $force]);
    echo "Restored {$result['restored']} (safety backup: {$result['pre_restore_backup']}). Sign in again.\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Restore failed: {$e->getMessage()}\n");
    exit(1);
}
