<?php
declare(strict_types=1);

// Live queue rows arrive from AMI with tenant-prefixed names ("{ctx}-{ext}")
// since the single-instance merge — tenant users must still see their own
// queues and never another tenant's.
define('BASE_PATH', dirname(__DIR__));
define('PUBLIC_PATH', BASE_PATH . '/public');
putenv('DB_DRIVER=sqlite'); putenv('DB_NAME=:memory:'); putenv('APP_URL=https://panel.example.test');
require BASE_PATH . '/app/bootstrap.php';

$app = App\Core\App::getInstance();
$app->boot();
$db = $app->db();
foreach (require BASE_PATH . '/resources/config/schema.php' as $sql) {
    $db->exec($sql);
}

$check = static function (bool $ok, string $label): void {
    if (!$ok) { throw new RuntimeException('FAIL: ' . $label); }
    echo 'PASS: ' . $label . PHP_EOL;
};

$alpha = $db->insert('tenants', ['name' => 'Alpha', 'context' => 'alpha', 'domain' => 'alpha.example.test', 'enabled' => 1]);
$db->insert('tenants', ['name' => 'Beta', 'context' => 'beta', 'domain' => 'beta.example.test', 'enabled' => 1]);
$db->insert('queues', ['tenant_id' => $alpha, 'extension' => '600', 'name' => 'Support', 'enabled' => 1]);

$password = password_hash('correct-horse', PASSWORD_DEFAULT);
$admin = $db->insert('users', ['tenant_id' => $alpha, 'username' => 'admin-alpha', 'password' => $password, 'role' => 'admin', 'active' => 1]);
$super = $db->insert('users', ['tenant_id' => null, 'username' => 'rootadmin', 'password' => $password, 'role' => 'superadmin', 'active' => 1]);

$_SERVER['HTTP_HOST'] = 'panel.example.test';
$app->auth()->login($admin);
$check(!$app->auth()->isSuperAdmin(), 'tenant admin is not super admin');

$amoRows = [
    ['name' => 'alpha-600', 'customers' => 2],   // own queue, prefixed by ConfigGenerator
    ['name' => 'beta-600',  'customers' => 0],   // other tenant, same extension number
    ['name' => 'beta-701',  'customers' => 1],   // other tenant queue the tenant has no row for
];

$method = new ReflectionMethod(App\Controllers\SystemController::class, 'tenantLiveRows');
$controller = new App\Controllers\SystemController();

$tenantRows = $method->invoke($controller, $amoRows, 'name', 'queues', ['extension']);
$names = array_column($tenantRows, 'name');
$check(in_array('alpha-600', $names, true),
    'the tenant sees its own tenant-prefixed queue');
$check(!in_array('beta-600', $names, true) && !in_array('beta-701', $names, true),
    'another tenant\'s queue with the same extension number stays filtered out');

$app->auth()->login($super);
$check($app->auth()->isSuperAdmin(), 'super admin login succeeds');
$superRows = $method->invoke($controller, $amoRows, 'name', 'queues', ['extension']);
$check(count($superRows) === count($amoRows),
    'super admin still sees every live queue');

echo "Live queue prefix smoke checks passed.\n";