<?php

declare(strict_types=1);

/** Generate all panel-managed Asterisk configuration from the current DB. */

define('BASE_PATH', dirname(__DIR__));
define('PUBLIC_PATH', BASE_PATH . '/public');

require BASE_PATH . '/app/bootstrap.php';

$app = App\Core\App::getInstance();
$app->boot();

$results = (new App\Services\Asterisk\ConfigApplier())->apply('all');

foreach ($results as $instance => $result) {
    echo $instance . ': ' . count($result['files']) . ' files'
        . ($result['online'] ? ' (reloaded)' : ' (AMI unreachable)') . PHP_EOL;
    foreach ($result['files'] as $file) {
        echo '  - ' . $file . PHP_EOL;
    }
}
