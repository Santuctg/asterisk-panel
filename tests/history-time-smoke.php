<?php
declare(strict_types=1);
define('BASE_PATH', dirname(__DIR__));
define('PUBLIC_PATH', BASE_PATH . '/public');
putenv('DB_DRIVER=sqlite'); putenv('DB_NAME=:memory:'); putenv('APP_TIMEZONE=UTC');
require BASE_PATH . '/app/bootstrap.php';
$app = App\Core\App::getInstance(); $app->boot(); $db = $app->db();
foreach (require BASE_PATH . '/resources/config/schema.php' as $sql) { $db->exec($sql); }
$tid = $db->insert('tenants', ['name' => 'T', 'context' => 't', 'timezone' => 'Asia/Dhaka', 'enabled' => 1]);
$eid = $db->insert('extensions', ['tenant_id' => $tid, 'extension' => '1001', 'name' => 'One', 'secret' => 'x', 'enabled' => 1]);

// The tracker must store UTC no matter which process runs it.
(new App\Services\Asterisk\ExtensionStatusTracker())->recordStatuses(['ext-' . $eid => 'Registered']);
$row = $db->one('SELECT * FROM extension_status_history WHERE extension_id = ?', [$eid]);
if (!$row) {
    throw new RuntimeException('History row missing.');
}
$stored = (string) $row['started_at'];
if (abs((strtotime($stored . ' UTC') ?: 0) - time()) > 10) {
    throw new RuntimeException('Tracker did not store a UTC timestamp: ' . $stored);
}

// Display converts that UTC value into the panel (tenant) timezone.
date_default_timezone_set('Asia/Dhaka');
$expected = date('M j, Y g:i A', strtotime($stored . ' UTC'));
if (format_history_date($stored) !== $expected) {
    throw new RuntimeException('format_history_date does not convert UTC to the panel timezone.');
}

// Timeline positions are computed on UTC epochs, not on local-time parsing.
$segments = status_timeline([
    ['status' => 'Registered', 'started_at' => gmdate('Y-m-d H:i:s', time() - 3600), 'ended_at' => null],
], time(), 24);
if (!$segments || $segments[0]['width'] < 4 || $segments[0]['width'] > 5) {
    throw new RuntimeException('Timeline did not place the UTC event correctly: ' . json_encode($segments));
}

$extensionsView = file_get_contents(BASE_PATH . '/themes/default/views/extensions/index.php');
if (!str_contains($extensionsView, 'format_history_date')) {
    throw new RuntimeException('Extension monitor still renders raw timestamps.');
}
$routesView = file_get_contents(BASE_PATH . '/themes/default/views/routes/index.php');
if (!str_contains($routesView, 'format_history_date')) {
    throw new RuntimeException('Trunk monitor still renders raw timestamps.');
}
if (!str_contains($extensionsView, 'history_timestamp') || !str_contains($routesView, 'history_timestamp')) {
    throw new RuntimeException('Monitor durations still parse stored timestamps as local time.');
}

// Topbar clock at 30% visibility.
$layout = file_get_contents(BASE_PATH . '/themes/default/layouts/app.php');
if (!str_contains($layout, 'id="topbarClock"')) {
    throw new RuntimeException('Topbar clock markup is missing.');
}
$js = file_get_contents(BASE_PATH . '/public/assets/js/app.js');
if (!str_contains($js, 'topbarClock')) {
    throw new RuntimeException('Topbar clock is not ticking.');
}
if (!str_contains($js, "hour12: true")) {
    throw new RuntimeException('Topbar clock does not use the panel 12-hour time format.');
}
$css = file_get_contents(BASE_PATH . '/public/assets/css/app.css');
if (!str_contains($css, '.topbar-clock') || !preg_match('/\.topbar-clock[^}]*opacity:\s*0?\.3/', $css)) {
    throw new RuntimeException('Topbar clock is not styled at 30% visibility.');
}

// Error pages render outside the controller layer: they must still apply
// the active tenant timezone or the topbar clock shows UTC (bootstrap default).
date_default_timezone_set('UTC');
apply_tenant_timezone();
if (date_default_timezone_get() !== 'Asia/Dhaka') {
    throw new RuntimeException('Tenant timezone was not applied outside controllers: ' . date_default_timezone_get());
}
$routerSrc = file_get_contents(BASE_PATH . '/app/Core/Router.php');
if (!str_contains($routerSrc, 'apply_tenant_timezone()')) {
    throw new RuntimeException('404 rendering does not apply the active tenant timezone.');
}
date_default_timezone_set('Asia/Dhaka');

echo "History time and topbar clock smoke checks passed.\n";
