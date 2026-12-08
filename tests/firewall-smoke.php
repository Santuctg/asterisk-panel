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

$check(is_file(BASE_PATH . '/scripts/firewall-helper.sh'), 'the firewall helper exists');
$helper = file_get_contents(BASE_PATH . '/scripts/firewall-helper.sh');
$check(str_contains($helper, 'ufw') && str_contains($helper, 'status'),
    'the helper wraps ufw');
// The helper validates every argument: only digits/proto and known verbs pass.
$check(str_contains($helper, '^[0-9]{1,5}$') || str_contains($helper, 'regex'),
    'port arguments are validated');
$check(is_file(BASE_PATH . '/scripts/install-firewall-helper.sh'), 'the firewall installer exists');
$installer = file_get_contents(BASE_PATH . '/scripts/install-firewall-helper.sh');
$check(str_contains($installer, 'sudoers') && str_contains($installer, 'asterisk-panel-firewall'),
    'the installer scopes the helper with sudoers');
$check(is_file(BASE_PATH . '/app/Controllers/FirewallController.php'), 'the firewall controller exists');
$check(is_file(BASE_PATH . '/themes/default/views/system/firewall.php'), 'the firewall view exists');
$routes = file_get_contents(BASE_PATH . '/resources/routes.php');
$check(str_contains($routes, '/system/firewall'), 'the firewall route is registered');
$nav = file_get_contents(BASE_PATH . '/themes/default/layouts/app.php');
$layouts = file_get_contents(BASE_PATH . '/themes/default/layouts/app.php');
$check(str_contains($layouts, '/system/firewall'), 'the firewall page is linked in navigation');
$controller = file_get_contents(BASE_PATH . '/app/Controllers/FirewallController.php');
$check(str_contains($controller, 'isSuperAdmin'), 'firewall management is superadmin-only');

echo "Firewall management smoke checks passed.\n";
