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
$check(isset($results['asterisk'], $results['asterisk@tenant_b']), 'apply covers the legacy and the tenant instance');
$check(!isset($results['asterisk@tenant_c']), 'apply skips disabled tenants');
$check($results['asterisk']['files'] !== [] && $results['asterisk@tenant_b']['files'] !== [], 'both instances generate files');
$check($results['asterisk']['online'] === false && $results['asterisk@tenant_b']['online'] === false, 'unreachable AMI is reported instead of throwing');

$routes = file_get_contents(BASE_PATH . '/app/Controllers/SystemController.php');
$check(str_contains($routes, 'ConfigApplier'), 'the panel apply action uses the per-instance applier');

echo "Config applier smoke checks passed.\n";
