<?php
declare(strict_types=1);
define('BASE_PATH', dirname(__DIR__));
define('PUBLIC_PATH', BASE_PATH . '/public');
putenv('DB_DRIVER=sqlite'); putenv('DB_NAME=:memory:');
require BASE_PATH . '/app/bootstrap.php';
$app = App\Core\App::getInstance(); $app->boot(); $db = $app->db();
foreach (require BASE_PATH . '/resources/config/schema.php' as $sql) { $db->exec($sql); }

$check = static function (bool $ok, string $label): void {
    if (!$ok) { throw new RuntimeException('FAIL: ' . $label); }
    echo 'PASS: ' . $label . PHP_EOL;
};

$a = $db->insert('tenants', ['name' => 'A', 'context' => 'tenant_a', 'enabled' => 1]);
$b = $db->insert('tenants', ['name' => 'B', 'context' => 'tenant_b', 'enabled' => 1]);

// Single instance: every tenant resolves to the legacy local instance.
$legacy = App\Services\Asterisk\AsteriskInstance::forTenant(null);
$check($legacy->isLegacy(), 'no tenant resolves to a per-tenant instance');
$check($legacy->configDir() === rtrim((string) config('asterisk.config_dir'), '/'), 'legacy instance uses the configured config dir');
$check($legacy->ami()['port'] === (int) config('asterisk.ami.port', 5038), 'legacy instance uses the configured AMI port');
$check($legacy->rtpRange() === [10000, 20000], 'legacy instance uses the default RTP range');
$check(App\Services\Asterisk\AsteriskInstance::forTenant($a)->isLegacy(), 'tenant A resolves to the legacy instance');
$check(App\Services\Asterisk\AsteriskInstance::forTenant($b)->isLegacy(), 'tenant B resolves to the legacy instance');

// The per-tenant instance tracking table is gone for good.
$schema = file_get_contents(BASE_PATH . '/resources/config/schema.php');
$check(!str_contains($schema, 'asterisk_instances'), 'schema no longer defines the instance table');
$migrate = file_get_contents(BASE_PATH . '/scripts/migrate.php');
$check(str_contains($migrate, 'DROP TABLE IF EXISTS asterisk_instances'), 'migration drops the instance table');

// ensureForTenant only repairs the SIP port; it never creates instance rows.
App\Services\Asterisk\AsteriskInstance::ensureForTenant($b);
$check(App\Services\Asterisk\AsteriskInstance::forTenant($b)->isLegacy(), 'repairing a tenant keeps it on the legacy instance');

// An instance can never share the main listener: a tenant without a port gets
// a unique one assigned during provisioning.
App\Services\Asterisk\AsteriskInstance::ensureForTenant($a);
$assigned = array_map(
    static fn (array $row): int => (int) $row['sip_port'],
    $db->all('SELECT sip_port FROM tenants WHERE id IN (?, ?) ORDER BY id', [$a, $b])
);
$check(min($assigned) > 0 && $assigned[0] !== $assigned[1]
    && !in_array(App\Services\Asterisk\SipPort::configured(), $assigned, true),
    'provisioning assigns unique SIP ports that never collide with the shared listener');

// Existing tenants must be repaired too, not just newly created ones.
$db->update('tenants', $b, ['sip_port' => null]);
App\Services\Asterisk\AsteriskInstance::ensureForTenant($b);
$repaired = (int) $db->scalar('SELECT sip_port FROM tenants WHERE id = ?', [$b]);
$check($repaired > 0 && $repaired !== App\Services\Asterisk\SipPort::configured(),
    're-provisioning repairs a missing SIP port on an existing tenant');

// 5060/5061 belong to the main Asterisk even when the global setting moved.
$db->update('tenants', $b, ['sip_port' => 5060]);
App\Services\Asterisk\AsteriskInstance::ensureForTenant($b);
$check((int) $db->scalar('SELECT sip_port FROM tenants WHERE id = ?', [$b]) !== 5060
    && (int) $db->scalar('SELECT sip_port FROM tenants WHERE id = ?', [$b]) !== 5061,
    're-provisioning moves a tenant off the standard SIP ports');

// AmiClient must always target the single legacy instance, never a tenant one.
$ami = new App\Services\Asterisk\AmiClient(App\Services\Asterisk\AsteriskInstance::forTenant($a));
$check($ami->instance()->isLegacy(), 'AMI client uses the resolved instance');
$client = new \App\Services\Asterisk\AmiClient();
$check($client->instance()->isLegacy(), 'AmiClient always uses legacy instance');

echo "Asterisk instance smoke checks passed.\n";
