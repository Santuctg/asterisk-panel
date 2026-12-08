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
$check(str_contains($helper, 'ufw --force enable') && str_contains($helper, '22/tcp'),
    'enable protects SSH/web ports before turning UFW on');
$check(str_contains($helper, 'ASTERISK_PANEL_INTERNAL') && str_contains($helper, '5070:5099'),
    'enable drops the internal listener band before conntrack');
$check(str_contains($helper, 'deny-port') && str_contains($helper, 'deny-range'),
    'the helper can add explicit deny rules');
$check(str_contains($helper, 'delete-allow-port') && str_contains($helper, 'delete-deny-range'),
    'the helper can delete allow and deny rules by spec');
$check(is_file(BASE_PATH . '/scripts/install-firewall-helper.sh'), 'the firewall installer exists');
$installer = file_get_contents(BASE_PATH . '/scripts/install-firewall-helper.sh');
$check(str_contains($installer, 'sudoers') && str_contains($installer, 'asterisk-panel-firewall'),
    'the installer scopes the helper with sudoers');
$check(is_file(BASE_PATH . '/app/Controllers/FirewallController.php'), 'the firewall controller exists');
$check(is_file(BASE_PATH . '/themes/default/views/system/firewall.php'), 'the firewall view exists');
$routes = file_get_contents(BASE_PATH . '/resources/routes.php');
$check(str_contains($routes, '/system/firewall'), 'the firewall route is registered');
$nav = file_get_contents(BASE_PATH . '/themes/default/layouts/app.php');
$check(str_contains($nav, '/system/firewall'), 'the firewall page is linked in navigation');
$controller = file_get_contents(BASE_PATH . '/app/Controllers/FirewallController.php');
$check(str_contains($controller, 'isSuperAdmin'), 'firewall management is superadmin-only');

// 3. Live ufw status output is parsed into a rule list for the page.
$sample = "Status: active\n\nTo                         Action      From\n--                         ------      ----\n5060/udp                   ALLOW       Anywhere                   # Asterisk Panel\n10000:20000/udp            ALLOW       Anywhere                   # Asterisk Panel\n22/tcp                     ALLOW       Anywhere                   # Asterisk Panel management\n5072/udp                   DENY        Anywhere                   # manual block\n5060/udp (v6)              ALLOW       Anywhere (v6)\n";
$rules = App\Controllers\FirewallController::parseRules($sample);
$check(count($rules) === 4, 'v6 duplicates and header lines are skipped');
$check($rules[0] === ['spec' => '5060/udp', 'action' => 'ALLOW', 'from' => 'Anywhere'], 'the first rule parses with spec, action and source');
$check($rules[3] === ['spec' => '5072/udp', 'action' => 'DENY', 'from' => 'Anywhere'], 'deny rules parse too');
// 22/80/443 are deletable from the web now (with a lockout warning).
$check(!method_exists(App\Controllers\FirewallController::class, 'isProtected'),
    'management ports are no longer locked from the web');
$check(str_contains($helper, '>= 1') && !str_contains($helper, '>= 1024'),
    'the helper accepts ports below 1024 for delete');

// 4. The page offers a manual add-rule form and a live rules table.
$view = file_get_contents(BASE_PATH . '/themes/default/views/system/firewall.php');
$check(str_contains($view, 'Add rule') && str_contains($view, 'foreach ($rules as $rule)'),
    'the view lists rules and has an add form');

// 5. Zones: named groups of CIDRs, applied to ports as scoped rules.
$schema = file_get_contents(BASE_PATH . '/resources/config/schema.php');
$check(str_contains($schema, 'firewall_zones'), 'the firewall_zones table exists');
$check(str_contains($schema, 'firewall_rules'), 'the declarative firewall_rules table exists');
$helper = file_get_contents(BASE_PATH . '/scripts/firewall-helper.sh');
$check(str_contains($helper, 'allow-from') && str_contains($helper, 'deny-from')
    && str_contains($helper, 'delete-allow-from') && str_contains($helper, 'delete-deny-from'),
    'the helper supports zone-scoped rules');
$check(str_contains($helper, 'validate_cidr'), 'the helper validates CIDR arguments');
$check(is_file(BASE_PATH . '/app/Controllers/ZoneController.php'), 'the zone controller exists');
$zc = file_get_contents(BASE_PATH . '/app/Controllers/ZoneController.php');
$check(str_contains($zc, 'isSuperAdmin'), 'zone management is superadmin-only');
$check(str_contains($zc, 'filter_var') || str_contains($zc, 'preg_match'),
    'the zone controller validates CIDRs before touching ufw');
$routes = file_get_contents(BASE_PATH . '/resources/routes.php');
$check(str_contains($routes, '/system/firewall/zones'), 'zone routes are registered');
$check(str_contains($view, 'Zones'), 'the firewall view shows zones');
$check(str_contains($view, '$zonePorts'), 'the view lists each zone\'s applied ports');

// 7. Declarative config workflow: policy card, staged changes, apply/rollback.
$check(str_contains($helper, 'default-incoming') && str_contains($helper, 'default-outgoing'),
    'the helper can set UFW default policies');
$fwRc = new ReflectionClass(App\Controllers\FirewallController::class);
foreach (['savePolicy', 'saveRule', 'deleteRule', 'applyChanges', 'rollback', 'diffRules'] as $m) {
    $check($fwRc->hasMethod($m), 'the firewall controller has ' . $m . '()');
}
$routes = file_get_contents(BASE_PATH . '/resources/routes.php');
$check(str_contains($routes, '/system/firewall/policy')
    && str_contains($routes, '/system/firewall/rules/save')
    && str_contains($routes, '/system/firewall/apply')
    && str_contains($routes, '/system/firewall/rollback'),
    'policy, rules, apply and rollback routes are registered');
$check(str_contains($view, 'Default incoming') && str_contains($view, 'Default outgoing')
    && str_contains($view, 'Preview') && str_contains($view, 'Validate')
    && str_contains($view, 'Rollback'),
    'the view has the policy card and staged-change buttons');
$check($fwRc->hasMethod('importLive'), 'the controller can import live UFW rules into the config');
$check(str_contains($routes, '/system/firewall/import'), 'the import route is registered');
$mig = file_get_contents(BASE_PATH . '/scripts/migrate.php');
$check(str_contains($mig, 'firewall_rules'), 'migrate ensures and seeds firewall_rules');

// 8. Diff: desired state vs live rules decides what Apply runs.
$desired = [
    ['action' => 'allow', 'proto' => 'udp', 'port' => '5060', 'from' => ''],
    ['action' => 'allow', 'proto' => 'both', 'port' => '53', 'from' => '127.0.0.1/32'],
];
$live = [
    ['action' => 'allow', 'proto' => 'udp', 'port' => '5060', 'from' => ''],
    ['action' => 'deny', 'proto' => 'udp', 'port' => '5072', 'from' => ''],
];
$diff = App\Controllers\FirewallController::diffRules(
    App\Controllers\FirewallController::desiredEntries($desired),
    $live
);
$check(count($diff['add']) === 2 && count($diff['remove']) === 1,
    'the diff expands "both" and removes rules missing from the config');
$grouped = App\Controllers\FirewallController::groupLiveEntries($live);
$check($grouped['deny|5072']['protos'] === ['udp' => true],
    'grouping keeps protocol mutations (PHP array copy regression)');
$both = App\Controllers\FirewallController::groupLiveEntries([
    ['action' => 'allow', 'proto' => 'udp', 'port' => '2222', 'from' => '10.0.0.0/8'],
    ['action' => 'allow', 'proto' => 'tcp', 'port' => '2222', 'from' => '10.0.0.0/8'],
    ['action' => 'allow', 'proto' => 'tcp', 'port' => '2222', 'from' => '10.1.0.0/8'],
]);
$check($grouped !== [] && $both['allow|2222']['protos'] === ['udp' => true, 'tcp' => true]
    && $both['allow|2222']['sources'] === ['10.0.0.0/8' => true, '10.1.0.0/8' => true],
    'grouping merges protocols and sources per port');

// 6. Rule parsing keeps the source column so zone rules can be deleted.
$sample2 = "5060/udp                   ALLOW IN    103.10.0.0/24            # Asterisk Panel\n";
$rules2 = App\Controllers\FirewallController::parseRules($sample2);
$check($rules2[0]['from'] === '103.10.0.0/24', 'zone-scoped rules parse with their source');

echo "Firewall management smoke checks passed.\n";
