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

$a = $db->insert('tenants', ['name' => 'Alpha', 'context' => 'alpha', 'domain' => 'alpha.example.com', 'sip_port' => 5062, 'enabled' => 1]);
$b = $db->insert('tenants', ['name' => 'Bravo', 'context' => 'bravo', 'domain' => 'bravo.example.com', 'sip_port' => 3400, 'enabled' => 1]);
$c = $db->insert('tenants', ['name' => 'NoDomain', 'context' => 'nodomain', 'enabled' => 1]);
App\Services\Asterisk\AsteriskInstance::ensureForTenant($a);
App\Services\Asterisk\AsteriskInstance::ensureForTenant($b);
$instanceB = App\Services\Asterisk\AsteriskInstance::forTenant($b);

$routes = App\Services\SipProxyManager::routes();
$check(isset($routes['alpha.example.com'], $routes['bravo.example.com']), 'every tenant domain is routed');
$check(!isset($routes['nodomain']), 'a tenant without a domain is not routable');
$routesB = App\Services\SipProxyManager::routesForTenant($b);
// Web ports are proxy listeners; routes point at unique INTERNAL ports.
$check(($routesB['alpha.example.com']['port'] ?? 0) === App\Services\SipProxyManager::internalPort($a)
    && ($routesB['bravo.example.com']['port'] ?? 0) === App\Services\SipProxyManager::internalPort($b),
    'routes point at the tenant internal ports');
$check($routesB['alpha.example.com']['port'] !== $routesB['bravo.example.com']['port'],
    'tenants sharing a web port still get distinct internal ports');
$check(($routesB['bravo.example.com']['instance'] ?? '') === $instanceB->serviceName(),
    'route knows the destination instance');

$cfg = App\Services\SipProxyManager::renderRoutes($routesB);
$check(str_contains($cfg, 'alpha.example.com') && str_contains($cfg, 'bravo.example.com'),
    'generated Kamailio routes map each domain to its instance');
$check(!str_contains($cfg, 'nodomain'), 'no route is generated for domain-less tenants');

$manager = new App\Services\SipProxyManager();
$check(str_contains($manager->kamailioConfig($cfg), 'listen=udp:0.0.0.0:5060')
    && str_contains($manager->kamailioConfig($cfg), 'Route to tenant Asterisk'),
    'Kamailio listens on the shared port and routes by tenant domain');
$check(!str_contains($manager->kamailioConfig($cfg), 'listen=udp:0.0.0.0:5062')
    && !str_contains($manager->kamailioConfig($cfg), 'listen=udp:0.0.0.0:3400'),
    'Kamailio listens only on the global port, not stale tenant ports');
$check(!str_contains($manager->kamailioConfig($cfg), 'mi_fifo')
    && str_contains($manager->kamailioConfig($cfg), 't_relay();')
    && str_contains($manager->kamailioConfig($cfg), 'loadmodule "pv.so"'),
    'Kamailio config uses modules and functions available in Ubuntu 24.04');
$check(str_contains($manager->kamailioConfig($cfg), 'route[PANEL_TENANT]')
    && str_contains($manager->kamailioConfig($cfg), 'sl_send_reply("404"'),
    'unknown domains fail closed');
$check(is_file(BASE_PATH . '/scripts/install-sip-proxy.sh'),
    'the proxy installer exists');
$installer = file_get_contents(BASE_PATH . '/scripts/install-sip-proxy.sh');
$check(str_contains($installer, 'kamailio') && str_contains($installer, '/etc/kamailio/kamailio.cfg'),
    'the installer writes the Kamailio config');
$check(str_contains($installer, 'asterisk-panel-proxy') && str_contains($installer, 'sudoers'),
    'the installer creates a scoped reload helper');

// Apply-config no longer regenerates proxy routes; provisioning still hands phones the global port.
$applier = file_get_contents(BASE_PATH . '/app/Services/Asterisk/ConfigApplier.php');
$check(!str_contains($applier, 'SipProxyManager'), 'apply-config no longer regenerates proxy routes');
$provisioning = file_get_contents(BASE_PATH . '/app/Services/ProvisioningService.php');
$check(str_contains($provisioning, 'SipPort::configured'),
    'provisioning hands phones the global port');

// Per-tenant SIP port fields are internal; the UI configures SIP globally.
$tenantForm = file_get_contents(BASE_PATH . '/themes/default/views/tenants/index.php');
foreach (['sip_port', 'sip_tcp_port', 'sip_tls_port'] as $field) {
    $check(!str_contains($tenantForm, "'{$field}'"), "tenant dialog no longer exposes {$field}");
}
$settingsView = file_get_contents(BASE_PATH . '/themes/default/views/system/settings.php');
$check(!str_contains($settingsView, 'tenant_sip_transports'),
    'tenant settings no longer exposes SIP port fields');
$tenantController = file_get_contents(BASE_PATH . '/app/Controllers/TenantController.php');
$check(!str_contains($tenantController, 'sipPorts'),
    'tenant controller no longer accepts per-tenant SIP ports');

$check(str_contains($manager->kamailioConfig($cfg), 'listen=udp:0.0.0.0:5060')
    && str_contains($manager->kamailioConfig($cfg), 'Route to tenant Asterisk'),
    'Kamailio listens on the shared port and routes by tenant domain');
$check(str_contains($cfg, 'alpha.example.com => 127.0.0.1:' . App\Services\SipProxyManager::internalPort($a)), 'the legacy-less tenant routes to its instance');

echo "SIP proxy manager smoke checks passed.\n";