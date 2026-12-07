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

$legacy = App\Services\Asterisk\AsteriskInstance::forTenant(null);
$check($legacy->isLegacy(), 'no tenant resolves to the legacy instance');
$check($legacy->configDir() === rtrim((string) config('asterisk.config_dir'), '/'), 'legacy instance uses the configured config dir');
$check($legacy->ami()['port'] === (int) config('asterisk.ami.port', 5038), 'legacy instance uses the configured AMI port');
$check($legacy->rtpRange() === [10000, 20000], 'legacy instance uses the default RTP range');

$a = $db->insert('tenants', ['name' => 'A', 'context' => 'tenant_a', 'enabled' => 1]);
$b = $db->insert('tenants', ['name' => 'B', 'context' => 'tenant_b', 'enabled' => 1]);
$check(App\Services\Asterisk\AsteriskInstance::forTenant($a)->isLegacy(), 'a tenant without an instance row falls back to legacy');

App\Services\Asterisk\AsteriskInstance::ensureForTenant($b);
$instance = App\Services\Asterisk\AsteriskInstance::forTenant($b);
$check(!$instance->isLegacy() && $instance->configDir() === '/etc/asterisk/tenants/tenant_b/asterisk_panel', 'tenant instance resolves its own config dir');
$check($instance->rootDir() === '/etc/asterisk/tenants/tenant_b', 'tenant instance root is the parent of the managed dir');
$check($instance->ami()['port'] > 5038 && $instance->httpPort() > 8088, 'tenant instance derives unique AMI and HTTP ports');
$check($instance->rtpRange()[0] > 20000, 'tenant instance keeps its RTP range outside the legacy one');
$check($instance->serviceName() === 'asterisk@tenant_b', 'tenant instance names its systemd unit');

$db->update('asterisk_instances', (int) $instance->id(), ['enabled' => 0]);
$check(App\Services\Asterisk\AsteriskInstance::forTenant($b)->isLegacy(), 'a disabled instance falls back to the legacy one');

$ami = new App\Services\Asterisk\AmiClient(App\Services\Asterisk\AsteriskInstance::forTenant($a));
$check($ami->instance()->isLegacy(), 'AMI client uses the resolved instance');

$schema = file_get_contents(BASE_PATH . '/resources/config/schema.php');
$check(str_contains($schema, 'asterisk_instances'), 'schema defines the instance table');
$migrate = file_get_contents(BASE_PATH . '/scripts/migrate.php');
$check(str_contains($migrate, 'asterisk_instances'), 'migration ensures the instance table');

echo "Asterisk instance smoke checks passed.\n";
