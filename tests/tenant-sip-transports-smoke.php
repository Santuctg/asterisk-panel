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
$settings = App\Services\Asterisk\SipPort::forTenant($tid);
$check(($settings['udp_port'] ?? 0) === 5060 && !empty($settings['tcp_enabled']) && !empty($settings['tls_enabled']),
    'a new tenant inherits the global SIP transport defaults');

$globals = App\Services\Asterisk\SipPort::forTenant(null);
$check($globals['udp_port'] === 5060, 'global settings still exist as defaults');
$check(!empty($globals['inherited']['udp_port']), 'global values are marked as inherited defaults');

// The tenants.sip_port column is authoritative for UDP.
$db->run('UPDATE tenants SET sip_port = 5080 WHERE id = ?', [$tid]);
$db->insert('settings', ['tenant_id' => $tid, 'key' => 'sip_tcp_enabled', 'value' => '0']);
$db->insert('settings', ['tenant_id' => $tid, 'key' => 'sip_tls_enabled', 'value' => '1']);
$db->insert('settings', ['tenant_id' => $tid, 'key' => 'sip_tls_port', 'value' => '5081']);
// A stale UDP settings override must not contradict the column.
$db->insert('settings', ['tenant_id' => $tid, 'key' => 'sip_udp_port', 'value' => '6060']);
$custom = App\Services\Asterisk\SipPort::forTenant($tid);
$check($custom['udp_port'] === 5080 && empty($custom['tcp_enabled']) && $custom['tls_port'] === 5081,
    'the tenants.sip_port column wins over any stale UDP settings override');
$check(empty($custom['inherited']['udp_port']) && empty($custom['inherited']['tls_port'])
    && !empty($custom['inherited']['tcp_port']),
    'overridden keys are marked, the rest stay inherited');

$other = $db->insert('tenants', ['name' => 'Other', 'context' => 'other', 'enabled' => 1]);
$check(App\Services\Asterisk\SipPort::forTenant($other)['udp_port'] === 5060,
    'one tenant override does not affect another tenant');

$check(array_key_exists('tenant_sip_port.manage', App\Core\Auth::assignableAbilities()),
    'the tenant SIP port permission is back');
$view = file_get_contents(BASE_PATH . '/themes/default/views/system/settings.php');
$check(str_contains($view, 'SIP transports') && str_contains($view, 'SipProxyManager::LISTEN_PORT'),
    'the SIP transports card shows the fixed global phone port');
$controller = file_get_contents(BASE_PATH . '/app/Controllers/SystemController.php');
$check(str_contains($controller, 'SIP transports are global'),
    'the settings controller saves global SIP transports');

echo "Tenant SIP transports smoke checks passed.\n";
