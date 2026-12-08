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

$check(is_file(BASE_PATH . '/scripts/firewall-helper.sh'), 'the firewall helper exists');
$helper = file_get_contents(BASE_PATH . '/scripts/firewall-helper.sh');
$check(str_contains($helper, 'ufw') && str_contains($helper, 'status'),
    'the helper wraps ufw');
// The helper validates every argument: only digits/proto and known verbs pass.
$check(str_contains($helper, '^[0-9]{1,5}$') || str_contains($helper, 'regex'),
    'port arguments are validated');
$check(str_contains($helper, 'ufw --force enable') && str_contains($helper, '22/tcp'),
    'enable protects SSH/web ports before turning UFW on');
$check(is_file(BASE_PATH . '/scripts/install-firewall-helper.sh'), 'the firewall installer exists');
$installer = file_get_contents(BASE_PATH . '/scripts/install-firewall-helper.sh');
$check(str_contains($installer, 'sudoers') && str_contains($installer, 'asterisk-panel-firewall'),
    'the installer scopes the helper with sudoers');
$check(is_file(BASE_PATH . '/app/Controllers/FirewallController.php'), 'the firewall controller exists');
$check(is_file(BASE_PATH . '/themes/default/views/system/firewall.php'), 'the firewall view exists');
$routes = file_get_contents(BASE_PATH . '/resources/routes.php');
$check(str_contains($routes, '/system/firewall'), 'the firewall route is registered');
$nav = file_get_contents(BASE_PATH . '/themes/default/layouts/app.php');
$layouts = file_get_contents(BASE_PATH . '/themes/default/layouts/app.php');
$check(str_contains($layouts, '/system/firewall'), 'the firewall page is linked in navigation');
$controller = file_get_contents(BASE_PATH . '/app/Controllers/FirewallController.php');
$check(str_contains($controller, 'isSuperAdmin'), 'firewall management is superadmin-only');

// 2. requiredPorts returns flat specs: [port, proto] arrays and 'range|udp'
//    strings - a nested array broke the RTP row rendering.
$rc = new ReflectionClass(App\Controllers\FirewallController::class);
$rp = $rc->getMethod('requiredPorts');
$fw = $rc->newInstance();
$db->insert('settings', ['tenant_id' => null, 'key' => 'sip_udp_port', 'value' => '5060']);
$db->insert('settings', ['tenant_id' => null, 'key' => 'sip_tcp_enabled', 'value' => '1']);
$db->insert('settings', ['tenant_id' => null, 'key' => 'sip_tcp_port', 'value' => '5061']);
$db->insert('settings', ['tenant_id' => null, 'key' => 'sip_tls_enabled', 'value' => '1']);
$db->insert('settings', ['tenant_id' => null, 'key' => 'sip_tls_port', 'value' => '5062']);
$ports = $rp->invoke($fw);
$check($ports[0] === [5060, 'udp'], 'the phone port is a [port, proto] pair');
$check($ports[1] === [5061, 'tcp'], 'the TCP port is a [port, proto] pair');
$check($ports[2] === [5062, 'tcp'], 'the TLS port is a [port, proto] pair');
$check($ports[3] === '10000:20000|udp', 'the RTP range is a range string, not a nested array');

echo "Firewall management smoke checks passed.\n";
