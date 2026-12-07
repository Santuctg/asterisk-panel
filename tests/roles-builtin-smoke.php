<?php
declare(strict_types=1);
define('BASE_PATH', dirname(__DIR__));
define('PUBLIC_PATH', BASE_PATH . '/public');
putenv('DB_DRIVER=sqlite'); putenv('DB_NAME=:memory:');
require BASE_PATH . '/app/bootstrap.php';
$app = App\Core\App::getInstance(); $app->boot(); $db = $app->db();
foreach (require BASE_PATH . '/resources/config/schema.php' as $sql) { $db->exec($sql); }
$tid = $db->insert('tenants', ['name' => 'Tenant', 'context' => 'tenant', 'enabled' => 1]);

App\Services\TenantRoles::ensure($db, $tid);
$rows = $db->all('SELECT slug, name, permissions FROM roles WHERE tenant_id = ? ORDER BY slug', [$tid]);
if (array_column($rows, 'slug') !== ['admin', 'user']) {
    throw new RuntimeException('Built-in roles were not seeded.');
}
$bySlug = [];
foreach ($rows as $row) { $bySlug[$row['slug']] = json_decode((string) $row['permissions'], true); }
if ($bySlug['admin'] !== App\Core\Auth::defaultPermissions('admin')) {
    throw new RuntimeException('Admin role permissions differ from the defaults.');
}
if ($bySlug['user'] !== App\Core\Auth::defaultPermissions('user')) {
    throw new RuntimeException('User role permissions differ from the defaults.');
}
App\Services\TenantRoles::ensure($db, $tid);
if ((int) $db->scalar('SELECT COUNT(*) FROM roles WHERE tenant_id = ?', [$tid]) !== 2) {
    throw new RuntimeException('Seeding is not idempotent.');
}

$migrate = file_get_contents(BASE_PATH . '/scripts/migrate.php');
if (!str_contains($migrate, 'TenantRoles::ensure')) {
    throw new RuntimeException('migrate.php does not seed built-in roles.');
}
$install = file_get_contents(BASE_PATH . '/scripts/install.php');
if (!str_contains($install, 'TenantRoles::ensure')) {
    throw new RuntimeException('install.php does not seed built-in roles.');
}
$tenantController = file_get_contents(BASE_PATH . '/app/Controllers/TenantController.php');
if (!str_contains($tenantController, 'TenantRoles::ensure')) {
    throw new RuntimeException('New tenants do not get built-in roles.');
}
$roleController = file_get_contents(BASE_PATH . '/app/Controllers/RoleController.php');
if (!str_contains($roleController, 'Built-in roles cannot be deleted')) {
    throw new RuntimeException('Built-in role delete guard is missing.');
}
$rolesView = file_get_contents(BASE_PATH . '/themes/default/views/roles/index.php');
if (substr_count($rolesView, 'data-select-all') < 2) {
    throw new RuntimeException('Role create and edit forms are missing select-all toggles.');
}
$appJs = file_get_contents(BASE_PATH . '/public/assets/js/app.js');
if (!str_contains($appJs, 'data-select-all')) {
    throw new RuntimeException('Select-all behavior is not wired in app.js.');
}
echo "Built-in roles smoke checks passed.\n";
