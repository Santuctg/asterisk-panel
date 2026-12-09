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

$a = $db->insert('tenants', ['name' => 'Alpha', 'context' => 'alpha', 'domain' => 'alpha.example.test', 'sip_port' => 5070, 'sip_tcp_port' => 5080, 'enabled' => 1]);
$b = $db->insert('tenants', ['name' => 'Bravo', 'context' => 'bravo', 'domain' => 'bravo.example.test', 'sip_port' => 6070, 'enabled' => 1]);
$extA = $db->insert('extensions', ['tenant_id' => $a, 'extension' => '1001', 'name' => 'ExtAlpha', 'secret' => 'secret-alpha', 'enabled' => 1]);
$extB = $db->insert('extensions', ['tenant_id' => $b, 'extension' => '2002', 'name' => 'ExtBravo', 'secret' => 'secret-bravo', 'enabled' => 1]);
$db->insert('trunks', ['tenant_id' => $a, 'name' => 'TrunkAlpha', 'host' => 'sip.alpha.test', 'username' => 'ua', 'secret' => 'tra', 'enabled' => 1]);
$db->insert('trunks', ['tenant_id' => $b, 'name' => 'TrunkBravo', 'host' => 'sip.bravo.test', 'username' => 'ub', 'secret' => 'trb', 'enabled' => 1]);
$db->insert('voicemail', ['tenant_id' => $a, 'extension_id' => $extA, 'pin' => '1111', 'name' => 'MailAlpha', 'email' => 'a@alpha.test', 'timezone' => 'UTC', 'enabled' => 1]);
$db->insert('voicemail', ['tenant_id' => $b, 'extension_id' => $extB, 'pin' => '2222', 'name' => 'MailBravo', 'email' => 'b@bravo.test', 'timezone' => 'UTC', 'enabled' => 1]);
$db->insert('moh_classes', ['tenant_id' => $a, 'name' => 'mohalpha', 'directory' => '/tmp/mohalpha']);
$db->insert('moh_classes', ['tenant_id' => $b, 'name' => 'mohbravo', 'directory' => '/tmp/mohbravo']);
// Both tenants use the same queue and park extensions: only tenant-prefixed
// section names keep them apart in the single shared instance.
$db->insert('queues', ['tenant_id' => $a, 'extension' => '600', 'name' => 'SupportAlpha', 'enabled' => 1]);
$db->insert('queues', ['tenant_id' => $b, 'extension' => '600', 'name' => 'SupportBravo', 'enabled' => 1]);
$db->insert('parking_lots', ['tenant_id' => $a, 'name' => 'ParkAlpha', 'extension' => '70', 'parked_range' => '701-750', 'return_extension' => '1001', 'enabled' => 1]);
$db->insert('parking_lots', ['tenant_id' => $b, 'name' => 'ParkBravo', 'extension' => '70', 'parked_range' => '761-810', 'return_extension' => '2002', 'enabled' => 1]);

// Single instance: the generator renders every tenant, and isolation comes
// from dialplan contexts + SIP realms, not from separate Asterisk processes.
$gen = new App\Services\Asterisk\ConfigGenerator();

$endpoints = $gen->renderPjsipEndpoints();
$check(str_contains($endpoints, 'secret-alpha') && str_contains($endpoints, 'secret-bravo'),
    'the shared config renders endpoints for every tenant');
$check(str_contains($endpoints, '[1001@alpha.example.test]') && str_contains($endpoints, '[2002@bravo.example.test]'),
    'each extension is realm-qualified so identical numbers stay apart');
$check(str_contains($endpoints, "context = alpha\n") && str_contains($endpoints, "context = bravo\n"),
    'each endpoint registers into its own tenant context');

$trunks = $gen->renderPjsipTrunks();
$check(str_contains($trunks, 'sip.alpha.test') && str_contains($trunks, 'sip.bravo.test'),
    'the shared config renders every trunk');

$dialplan = $gen->renderDialplan();
$check(str_contains($dialplan, 'TENANT: Alpha') && str_contains($dialplan, 'TENANT: Bravo'),
    'the dialplan contains a section for every tenant');
$check(str_contains($dialplan, "[alpha]\n") && str_contains($dialplan, "[bravo]\n"),
    'each tenant keeps its own dialplan context');
$check(!preg_match('/^include => (alpha|bravo)$/m', $dialplan),
    'no tenant context includes another tenant context');

$voicemail = $gen->renderVoicemail();
$check(str_contains($voicemail, 'MailAlpha') && str_contains($voicemail, 'MailBravo'),
    'voicemail boxes for every tenant live in the shared config');
$moh = $gen->renderMusicOnHold();
$check(str_contains($moh, 'mohalpha') && str_contains($moh, 'mohbravo'),
    'music-on-hold classes for every tenant live in the shared config');
$check(str_contains($moh, 'cache_classes = yes') && !str_contains($moh, 'cachemclasses'),
    'music-on-hold uses the option name Asterisk understands');
$ports = $gen->renderPjsipPort();
// The single Asterisk instance binds the global SIP UDP port; tenant web
// ports (6070) must never appear in its files.
$check(str_contains($ports, 'bind = 0.0.0.0:' . App\Services\Asterisk\SipPort::configured())
    && !str_contains($ports, 'bind = 0.0.0.0:6070'),
    'transports bind the global SIP UDP port, never a tenant web port');

$shared = new App\Services\Asterisk\ConfigGenerator();
$sharedEndpoints = $shared->renderPjsipEndpoints();
$check(str_contains($sharedEndpoints, 'secret-alpha') && str_contains($sharedEndpoints, 'secret-bravo'),
    'the shared generator renders every tenant, even ones with their own instance');
$sharedDialplan = $shared->renderDialplan();
$check(str_contains($sharedDialplan, 'TENANT: Alpha') && str_contains($sharedDialplan, 'TENANT: Bravo'),
    'the shared dialplan renders every tenant');

$queues = $shared->renderQueues();
$check(preg_match('/\[\w+-\d+\]/', $queues) === 1 || !str_contains($queues, '['),
    'Queue sections are tenant-prefixed');
$check(str_contains($queues, "[alpha-600]") && str_contains($queues, "[bravo-600]") && !str_contains($queues, "[600]"),
    'the same queue extension cannot collide across tenants');
$check(str_contains($sharedDialplan, 'Queue(alpha-600') && str_contains($sharedDialplan, 'Queue(bravo-600'),
    'the dialplan dials the tenant-prefixed queue name');

$parking = $shared->renderParking();
$check(str_contains($parking, 'parkext = alpha-70') && str_contains($parking, 'parkext = bravo-70')
    && !preg_match('/^parkext = 70$/m', $parking),
    'parkext is tenant-prefixed');

$sharedPorts = $shared->renderPjsipPort();
$check(str_contains($sharedPorts, 'bind = 0.0.0.0:' . App\Services\Asterisk\SipPort::configured())
    && !str_contains($sharedPorts, 'bind = 0.0.0.0:6070')
    && !str_contains($sharedPorts, 'bind = 0.0.0.0:5070'),
    'the shared instance binds the global SIP UDP port');

echo "Tenant config isolation smoke checks passed.\n";
