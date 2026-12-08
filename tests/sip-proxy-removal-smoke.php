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

// There is no shared proxy: phones use their tenant's own assigned port.
$check(!defined('App\Services\SipProxyManager::PHONE_AUTH_PORT'),
    'no shared phone-auth port exists');
$check(!is_file(BASE_PATH . '/scripts/install-sip-proxy.sh'),
    'the proxy installer is removed');
$provisioning = file_get_contents(BASE_PATH . '/app/Services/ProvisioningService.php');
$check(str_contains($provisioning, 'SipPort::tenantPort'),
    'provisioning hands phones their tenant SIP port');
$check(!str_contains($provisioning, 'PHONE_AUTH_PORT'),
    'provisioning no longer references a shared proxy port');
$applier = file_get_contents(BASE_PATH . '/app/Services/Asterisk/ConfigApplier.php');
$check(!str_contains($applier, 'SipProxyManager'),
    'apply-config no longer regenerates proxy routes');
$check(str_contains($applier, 'needsRestart'),
    'the applier flags instances whose transports changed and need a restart');
$systemController = file_get_contents(BASE_PATH . '/app/Controllers/SystemController.php');
$check(!str_contains($systemController, 'phone authentication port'),
    'the auth-port validation message is gone');

echo "SIP proxy removal smoke checks passed.\n";
