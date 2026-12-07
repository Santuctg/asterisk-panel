#!/usr/bin/env php
<?php

declare(strict_types=1);

/** Create a panel backup from the command line (run as root for recordings). */

define('BASE_PATH', dirname(__DIR__));
define('PUBLIC_PATH', BASE_PATH . '/public');
require BASE_PATH . '/app/bootstrap.php';

$app = App\Core\App::getInstance();
$app->boot();

$options = ['include_asterisk' => true, 'include_recordings' => false];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--recordings') {
        $options['include_recordings'] = true;
    } elseif ($arg === '--no-asterisk') {
        $options['include_asterisk'] = false;
    } elseif ($arg === '-h' || $arg === '--help') {
        echo "Usage: php scripts/backup.php [--recordings] [--no-asterisk]\n";
        exit(0);
    } else {
        fwrite(STDERR, "Unknown option: {$arg}\n");
        exit(2);
    }
}

try {
    $result = (new App\Services\BackupService())->create($options);
    echo "Backup created: {$result['name']}\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Backup failed: {$e->getMessage()}\n");
    exit(1);
}
