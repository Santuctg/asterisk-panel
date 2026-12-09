<?php
declare(strict_types=1);
define('BASE_PATH', dirname(__DIR__));
define('PUBLIC_PATH', BASE_PATH . '/public');
putenv('DB_DRIVER=sqlite'); putenv('DB_NAME=:memory:'); putenv('APP_URL=https://panel.example.test');
require BASE_PATH . '/app/bootstrap.php';
$app = App\Core\App::getInstance(); $app->boot(); $db = $app->db();
foreach (require BASE_PATH . '/resources/config/schema.php' as $sql) { $db->exec($sql); }

$check = static function (bool $ok, string $label): void {
    if (!$ok) { throw new RuntimeException('FAIL: ' . $label); }
    echo 'PASS: ' . $label . PHP_EOL;
};

// Phones share one port via the proxy; tenant ports are internal and unique.
$check(method_exists('App\Services\SipProxyManager', 'LISTEN_PORT')
    && App\Services\SipProxyManager::LISTEN_PORT() === 5060,
    'the shared phone port defaults to 5060');
$check(is_file(BASE_PATH . '/scripts/install-sip-proxy.sh'),
    'the proxy installer exists');
$provisioning = file_get_contents(BASE_PATH . '/app/Services/ProvisioningService.php');
$check(str_contains($provisioning, 'SipPort::configured'),
    'provisioning hands every phone the global port');
$applier = file_get_contents(BASE_PATH . '/app/Services/Asterisk/ConfigApplier.php');
$check(!str_contains($applier, 'SipProxyManager'),
    'apply-config no longer regenerates proxy routes');
$systemController = file_get_contents(BASE_PATH . '/app/Controllers/SystemController.php');
$check(str_contains($systemController, 'SIP transports are global'),
    'the global SIP model is documented in the save path');

echo "SIP proxy restore smoke checks passed.\n";
