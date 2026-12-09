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

// 1. The UDP port field uses the standard field helper: label + input + hint
//    as direct children, so the info-tooltip JS can enhance it.
$view = file_get_contents(BASE_PATH . '/themes/default/views/system/settings.php');
$check(str_contains($view, "field_text('sip_udp_port', 'SIP UDP port (phones)'"),
    'the UDP port field is a standard field_text with label and hint');
$check(!str_contains($view, "field_text('sip_udp_port', ''"),
    'the UDP port field is not nested in a second field div');

// 2. Every phone registers on the single global port; stale tenant ports are ignored.
$db->insert('tenants', ['name' => 'Stale', 'context' => 'stale', 'domain' => 'stale.example.com', 'sip_port' => 6060, 'enabled' => 1]);
$check(App\Services\Asterisk\SipPort::configured() === 5060,
    'the single instance listens only on the global port (stale tenant ports ignored)');

// 3. Apply restarts instances automatically via a restricted helper.
$check(is_file(BASE_PATH . '/scripts/asterisk-restart-helper.sh'),
    'the restart helper exists');
$helper = file_get_contents(BASE_PATH . '/scripts/asterisk-restart-helper.sh');
$check(str_contains($helper, 'systemctl restart') && str_contains($helper, 'asterisk@'),
    'the helper restarts asterisk and asterisk@ instances');
$check(str_contains($helper, 'EUID') || str_contains($helper, 'root'),
    'the helper requires root');
$applier = file_get_contents(BASE_PATH . '/app/Services/Asterisk/ConfigApplier.php');
$check(str_contains($applier, 'restartInstances'),
    'the applier restarts instances when transports change');
$installer = file_get_contents(BASE_PATH . '/scripts/install-restart-helper.sh');
$check(str_contains($installer, 'sudoers') && str_contains($installer, 'asterisk-panel-restart'),
    'the installer scopes the helper with sudoers');

echo "SIP transport fixes smoke checks passed.\n";
