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

$tid = $db->insert('tenants', ['name' => 'Acme', 'context' => 'acme', 'domain' => 'acme.example.com', 'enabled' => 1]);
$uid = $db->insert('users', [
    'tenant_id' => $tid, 'username' => 'admin1', 'role' => 'admin',
    'password' => password_hash('x', PASSWORD_DEFAULT), 'active' => 1,
]);
$app->auth()->login($uid);
$_SESSION['active_tenant'] = $tid;

// Saving Off persists tenant-scoped 0 overrides through the real controller.
$controller = new App\Controllers\SystemController();
$post = static fn (string $tcp, string $tls): App\Core\Request => new App\Core\Request('POST', '/system/settings', [], [
    'panel_name' => 'Panel', 'timezone' => 'UTC', 'recording_mode' => 'off', 'recording_start' => 'full',
    'sip_udp_port' => '5063', 'sip_tcp_enabled' => $tcp, 'sip_tcp_port' => '5070',
    'sip_tls_enabled' => $tls, 'sip_tls_port' => '5071',
]);
$controller->saveSettings($post('0', '0'));

$settings = App\Services\Asterisk\SipPort::forTenant($tid);
$check(empty($settings['tcp_enabled']) && empty($settings['tls_enabled']),
    'saving Off persists tenant-scoped disabled overrides');
$check((string) $db->scalar("SELECT value FROM settings WHERE tenant_id = ? AND `key` = 'sip_tcp_enabled'", [$tid]) === '0',
    'the TCP override is written to the settings table');

$controller->saveSettings($post('1', '1'));
$settings = App\Services\Asterisk\SipPort::forTenant($tid);
$check(!empty($settings['tcp_enabled']) && !empty($settings['tls_enabled']),
    'saving On re-enables the tenant transports');

$controller->saveSettings($post('0', '0'));
App\Services\Asterisk\AsteriskInstance::ensureForTenant($tid);
$instance = App\Services\Asterisk\AsteriskInstance::forTenant($tid);
$gen = new App\Services\Asterisk\ConfigGenerator($instance);
$cfg = $gen->renderPjsipPort();
$check(!str_contains($cfg, 'protocol = tcp') && !str_contains($cfg, 'protocol = tls'),
    'disabled tenant transports are not generated');

echo "Tenant SIP toggle smoke checks passed.\n";
