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

// Two tenants assigned the SAME web port, plus one on the default port.
$a = $db->insert('tenants', ['name' => 'A', 'context' => 'ta', 'domain' => 'a.example.com', 'sip_port' => 3400, 'enabled' => 1]);
$b = $db->insert('tenants', ['name' => 'B', 'context' => 'tb', 'domain' => 'b.example.com', 'sip_port' => 3400, 'enabled' => 1]);
$c = $db->insert('tenants', ['name' => 'C', 'context' => 'tc', 'domain' => 'c.example.com', 'enabled' => 1]);
App\Services\Asterisk\AsteriskInstance::ensureForTenant($a);
App\Services\Asterisk\AsteriskInstance::ensureForTenant($b);
App\Services\Asterisk\AsteriskInstance::ensureForTenant($c);

// The proxy listens on 5060 (default) AND on the assigned 3400.
$ports = App\Services\SipProxyManager::proxyPorts();
$check(in_array(5060, $ports, true) && in_array(3400, $ports, true),
    'the proxy listens on the default and assigned ports');

// Internal Asterisk ports are unique and never a proxy port.
$ia = App\Services\SipProxyManager::internalPort($a, 3400);
$ib = App\Services\SipProxyManager::internalPort($b, 3400);
$ic = App\Services\SipProxyManager::internalPort($c, null);
$check($ia !== $ib && $ia !== $ic && $ib !== $ic, 'internal ports are unique');
$check(!in_array($ia, App\Services\SipProxyManager::proxyPorts(), true)
    && !in_array($ib, App\Services\SipProxyManager::proxyPorts(), true),
    'internal ports never collide with proxy listeners');

// Routes point every domain at the tenant's derived internal port.
$routes = App\Services\SipProxyManager::routes();
$check(count($routes) === 3, 'all three domains are routed');
foreach ($routes as $domain => $info) {
    if ($domain === 'a.example.com') { $check($info['port'] === 5071, 'A routes to its internal port'); }
    if ($domain === 'b.example.com') { $check($info['port'] === 5072, 'B routes to its internal port'); }
    if ($domain === 'c.example.com') { $check($info['port'] === 5073, 'C routes to its internal port'); }
}

// Kamailio config has a listener per proxy port.
$cfg = App\Services\SipProxyManager::kamailioConfig(App\Services\SipProxyManager::renderRoutes($routes));
$check(str_contains($cfg, 'listen=udp:0.0.0.0:5060') && str_contains($cfg, 'listen=udp:0.0.0.0:3400'),
    'Kamailio listens on every assigned port');

// Provisioning gives phones the tenant's WEB port.
$device = ['tenant_id' => $a, 'mac' => '001565aabbcc', 'vendor' => 'generic', 'model' => '', 'extension_id' => $db->insert('extensions', ['tenant_id' => $a, 'extension' => '1001', 'name' => 'X', 'secret' => 's', 'enabled' => 1]), 'description' => ''];
$body = (new App\Services\ProvisioningService())->render($device)['body'];
$check(str_contains($body, 'sip_port=3400'), 'provisioning hands phones the tenant web port');

echo "Multiport proxy smoke checks passed.\n";
