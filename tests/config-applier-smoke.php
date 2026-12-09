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

$a = $db->insert('tenants', ['name' => 'A', 'context' => 'tenant_a', 'enabled' => 1]);
$b = $db->insert('tenants', ['name' => 'B', 'context' => 'tenant_b', 'enabled' => 1]);
$db->insert('tenants', ['name' => 'C', 'context' => 'tenant_c', 'enabled' => 0]);
App\Services\Asterisk\AsteriskInstance::ensureForTenant($b);

$results = (new App\Services\Asterisk\ConfigApplier())->apply('settings');
$check(isset($results['asterisk']) && count($results) === 1, 'apply targets the single shared instance');
$check(!isset($results['asterisk@tenant_b'], $results['asterisk@tenant_c']), 'apply ignores per-tenant instances');
$check($results['asterisk']['files'] !== [], 'the instance generates files');
$check($results['asterisk']['online'] === false, 'unreachable AMI is reported instead of throwing');

$routes = file_get_contents(BASE_PATH . '/app/Controllers/SystemController.php');
$check(str_contains($routes, 'ConfigApplier'), 'the panel apply action uses the applier');

$check(!str_contains(file_get_contents(__DIR__ . '/../app/Services/Asterisk/ConfigApplier.php'), 'kamailio'),
    'ConfigApplier has no Kamailio references');
$check(!str_contains(file_get_contents(__DIR__ . '/../app/Services/Asterisk/ConfigApplier.php'), 'SipProxyManager'),
    'ConfigApplier has no SipProxyManager references');

echo "Config applier smoke checks passed.\n";
