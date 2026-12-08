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

App\Services\Asterisk\AsteriskInstance::ensureForTenant($a);
$instance = App\Services\Asterisk\AsteriskInstance::forTenant($a);
$gen = new App\Services\Asterisk\ConfigGenerator($instance);

$endpoints = $gen->renderPjsipEndpoints();
$check(str_contains($endpoints, 'secret-alpha') && !str_contains($endpoints, 'secret-bravo') && !str_contains($endpoints, 'ExtBravo'),
    'isolated endpoints contain only the instance tenant');
$trunks = $gen->renderPjsipTrunks();
$check(str_contains($trunks, 'sip.alpha.test') && !str_contains($trunks, 'sip.bravo.test'),
    'isolated trunks contain only the instance tenant');
$dialplan = $gen->renderDialplan();
$check(str_contains($dialplan, 'TENANT: Alpha') && !str_contains($dialplan, 'TENANT: Bravo') && !str_contains($dialplan, '[bravo]'),
    'isolated dialplan contains only the instance tenant');
$voicemail = $gen->renderVoicemail();
$check(str_contains($voicemail, 'MailAlpha') && !str_contains($voicemail, 'MailBravo'),
    'isolated voicemail contains only the instance tenant');
$moh = $gen->renderMusicOnHold();
$check(str_contains($moh, 'mohalpha') && !str_contains($moh, 'mohbravo'),
    'isolated music-on-hold contains only the instance tenant');
$check(str_contains($moh, 'cache_classes = yes') && !str_contains($moh, 'cachemclasses'),
    'music-on-hold uses the option name Asterisk understands');
$ports = $gen->renderPjsipPort();
// Tenant A (id 1) binds its derived internal port; tenant B's web port
// (6070) must not appear in A's instance file.
$check(str_contains($ports, 'bind = 0.0.0.0:' . App\Services\SipProxyManager::internalPort($a))
    && !str_contains($ports, 'bind = 0.0.0.0:6070'),
    'isolated transports bind only the instance tenant ports');

$shared = new App\Services\Asterisk\ConfigGenerator();
$sharedEndpoints = $shared->renderPjsipEndpoints();
$check(!str_contains($sharedEndpoints, 'secret-alpha') && str_contains($sharedEndpoints, 'secret-bravo'),
    'the shared generator drops tenants that have their own instance');

echo "Tenant config isolation smoke checks passed.\n";
