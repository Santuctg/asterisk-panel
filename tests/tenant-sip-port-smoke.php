<?php
declare(strict_types=1);
define('BASE_PATH', dirname(__DIR__));
define('PUBLIC_PATH', BASE_PATH . '/public');
putenv('DB_DRIVER=sqlite'); putenv('DB_NAME=:memory:');
putenv('APP_URL=https://pbx.example.test');
require BASE_PATH . '/app/bootstrap.php';
$app = App\Core\App::getInstance(); $app->boot(); $db = $app->db();
foreach (require BASE_PATH . '/resources/config/schema.php' as $sql) { $db->exec($sql); }

$check = static function (bool $ok, string $label): void {
    if (!$ok) { throw new RuntimeException('FAIL: ' . $label); }
    echo 'PASS: ' . $label . PHP_EOL;
};

$check(App\Services\Asterisk\SipPort::valid('5070'), 'a normal SIP port is valid');
$check(!App\Services\Asterisk\SipPort::valid('80')
    && !App\Services\Asterisk\SipPort::valid('15000')
    && !App\Services\Asterisk\SipPort::valid('abc'),
    'privileged, RTP-range and non-numeric ports are rejected');

$a = $db->insert('tenants', ['name' => 'A', 'context' => 'tenant_a', 'domain' => 'a.example.test', 'sip_port' => 5070, 'enabled' => 1]);
$b = $db->insert('tenants', ['name' => 'B', 'context' => 'tenant_b', 'domain' => 'b.example.test', 'enabled' => 1]);
$extA = $db->insert('extensions', ['tenant_id' => $a, 'extension' => '1001', 'name' => 'A1', 'secret' => 's1', 'enabled' => 1]);
$db->insert('extensions', ['tenant_id' => $b, 'extension' => '1001', 'name' => 'B1', 'secret' => 's2', 'enabled' => 1]);
$db->insert('trunks', ['tenant_id' => $a, 'name' => 'A udp', 'host' => 'sip.a.test', 'username' => 'ua', 'secret' => 'ta', 'transport' => 'udp', 'enabled' => 1]);
$db->insert('trunks', ['tenant_id' => $a, 'name' => 'A tls', 'host' => 'sip.a.test', 'username' => 'ua', 'secret' => 'ta', 'transport' => 'tls', 'enabled' => 1]);

$gen = new App\Services\Asterisk\ConfigGenerator();
$ports = $gen->renderPjsipPort();
$check(str_contains($ports, "[panel-transport-udp]\ntype = transport\nprotocol = udp\nbind = 0.0.0.0:5060")
    && str_contains($ports, "[panel-transport-udp-5070]\ntype = transport\nprotocol = udp\nbind = 0.0.0.0:5070"),
    'a tenant SIP port gets its own UDP transport next to the global one');

$endpoints = $gen->renderPjsipEndpoints();
$check(str_contains($endpoints, "[1001@a.example.test](endpoint_basic)\ncontext = tenant_a\ntransport = panel-transport-udp-5070"),
    'tenant extensions bind to their tenant transport');
$startB = strpos($endpoints, '[1001@b.example.test](endpoint_basic)');
$blockB = $startB === false ? '' : substr($endpoints, $startB, (int) strpos($endpoints, '[', $startB + 1) - $startB);
$check($blockB !== '' && !str_contains($blockB, 'panel-transport-udp-5070'),
    'tenants without a port keep the global transport');

$trunks = $gen->renderPjsipTrunks();
$check(str_contains($trunks, 'transport = panel-transport-udp-5070')
    && str_contains($trunks, 'transport = panel-transport-tls'),
    'tenant UDP trunks use the tenant port while TLS trunks keep the TLS transport');

// Per-tenant TCP/TLS ports.
$db->update('tenants', $a, ['sip_tcp_port' => 5080, 'sip_tls_port' => 5081]);
$db->insert('trunks', ['tenant_id' => $a, 'name' => 'A tcp', 'host' => 'sip.a.test', 'username' => 'ua', 'secret' => 'ta', 'transport' => 'tcp', 'enabled' => 1]);
$gen = new App\Services\Asterisk\ConfigGenerator();
$ports = $gen->renderPjsipPort();
$check(str_contains($ports, "[panel-transport-tcp-5080]\ntype = transport\nprotocol = tcp\nbind = 0.0.0.0:5080")
    && str_contains($ports, "[panel-transport-tls-5081]\ntype = transport\nprotocol = tls\nbind = 0.0.0.0:5081")
    && str_contains($ports, 'cert_file = /etc/asterisk/keys/asterisk-panel.crt'),
    'tenant TCP and TLS ports get their own transports');
$check(str_contains($gen->renderPjsipTrunks(), 'transport = panel-transport-tcp-5080'),
    'tenant TCP trunks use the tenant TCP transport');

$db->insert('settings', ['tenant_id' => null, 'key' => 'sip_tcp_enabled', 'value' => '0']);
$disabledPorts = (new App\Services\Asterisk\ConfigGenerator())->renderPjsipPort();
$check(!str_contains($disabledPorts, '[panel-transport-tcp-5080]'),
    'tenant TCP transport is omitted while global TCP is off');

$device = ['tenant_id' => $a, 'mac' => '001565aabbcc', 'vendor' => 'generic', 'model' => '', 'extension_id' => $extA, 'description' => 'Desk'];
$body = (new App\Services\ProvisioningService())->render($device)['body'];
$check(str_contains($body, 'sip_port=' . App\Services\SipProxyManager::PHONE_AUTH_PORT),
    'provisioning hands every phone the shared SIP proxy port');

$schema = file_get_contents(BASE_PATH . '/resources/config/schema.php');
$check(str_contains($schema, 'sip_port') && str_contains($schema, 'sip_tcp_port') && str_contains($schema, 'sip_tls_port'), 'tenant schema carries sip_port, sip_tcp_port and sip_tls_port');
$migrate = file_get_contents(BASE_PATH . '/scripts/migrate.php');
$check(str_contains($migrate, 'sip_port') && str_contains($migrate, 'sip_tls_port'), 'migration adds the SIP port columns');
$view = file_get_contents(BASE_PATH . '/themes/default/views/tenants/index.php');
$check(!str_contains($view, "field_text('sip_port'"), 'tenant form no longer exposes SIP port fields');
$controller = file_get_contents(BASE_PATH . '/app/Controllers/TenantController.php');
$check(!str_contains($controller, 'sipPorts'), 'tenant controller ignores per-tenant SIP ports');

$check(array_key_exists('tenant_sip_port.manage', App\Core\Auth::assignableAbilities()),
    'the tenant SIP port role permission exists');
$settingsView = file_get_contents(BASE_PATH . '/themes/default/views/system/settings.php');
$check(!str_contains($settingsView, 'tenant_sip_'),
    'tenant settings no longer expose per-tenant SIP ports');
$systemController = file_get_contents(BASE_PATH . '/app/Controllers/SystemController.php');
$check(str_contains($systemController, 'sip_udp_port'), 'system controller saves tenant SIP transports');
$rolesView = file_get_contents(BASE_PATH . '/themes/default/views/roles/index.php');
$check(str_contains($rolesView, 'tenant_sip_port.manage'), 'role editor lists the tenant SIP port permission');

$appJs = file_get_contents(BASE_PATH . '/public/assets/js/app.js');
$check(str_contains($body, 'sip_port=' . App\Services\SipProxyManager::PHONE_AUTH_PORT),
    'provisioning hands every phone the shared auth port (5060)');
$appJs = file_get_contents(BASE_PATH . '/public/assets/js/app.js');
$check(str_contains($appJs, 'data-transport-clear'), 'shared transport toggles still clear their port on submit');

// A tenant SIP port must never collide with the proxy or another tenant.
$controllerCode = file_get_contents(BASE_PATH . '/app/Controllers/SystemController.php');
$check(str_contains($controllerCode, 'already in use by another tenant')
    && str_contains($controllerCode, 'phone authentication port'),
    'saving a colliding SIP port is rejected with a clear error');

echo "Tenant SIP port smoke checks passed.\n";
