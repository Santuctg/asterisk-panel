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

// One global phone port; no per-tenant web ports anywhere.
$check(\App\Services\Asterisk\SipPort::configured() === 5060 || \App\Services\Asterisk\SipPort::configured() >= 1024,
    'SipPort::configured returns a valid port');
$check(method_exists('App\Services\SipProxyManager', 'proxyPorts')
    && App\Services\SipProxyManager::proxyPorts() === [5060],
    'the proxy listens only on the global port');
$provisioning = file_get_contents(BASE_PATH . '/app/Services/ProvisioningService.php');
$check(str_contains($provisioning, 'SipPort::configured()') && !str_contains($provisioning, 'tenantPort'),
    'provisioning hands every phone the global port');
$settingsView = file_get_contents(BASE_PATH . '/themes/default/views/system/settings.php');
$check(str_contains($settingsView, "'sip_udp_port'") && str_contains($settingsView, "'sip_tcp_enabled'")
    && str_contains($settingsView, "'sip_tls_enabled'"),
    'the settings card has an editable global UDP port plus TCP/TLS switches');
$systemController = file_get_contents(BASE_PATH . '/app/Controllers/SystemController.php');
$check(substr_count($systemController, "'sip_udp_port'") <= 2
    && !str_contains($systemController, "UPDATE tenants SET sip_port"),
    'the controller no longer saves a per-tenant UDP port');
$db = $app->db();
// Internal ports remain derived from tenant id, skipping the single proxy port.
$check(App\Services\SipProxyManager::internalPort(1) === 5071,
    'internal ports stay derived (5070 + id)');

echo "Global SIP port smoke checks passed.\n";
