<?php
declare(strict_types=1);
define('BASE_PATH', dirname(__DIR__));
define('PUBLIC_PATH', BASE_PATH . '/public');
putenv('DB_DRIVER=sqlite'); putenv('DB_NAME=:memory:'); putenv('APP_URL=https://panel.example.com');
$tmp = sys_get_temp_dir() . '/ssl-info-' . getmypid();
@mkdir($tmp, 0700, true);
file_put_contents("$tmp/fake-sudo", "#!/usr/bin/env bash\nshift\nexec \"\$@\"\n");
file_put_contents("$tmp/fake-helper", <<<'SH'
#!/usr/bin/env bash
case "${2:-}" in
    panel.example.com)
        echo '{"domain":"panel.example.com","issuer":"CN=Test CA","not_before":"2026-01-01T00:00:00Z","not_after":"2026-12-31T00:00:00Z","days_left":24,"sans":"DNS:panel.example.com"}';;
    pbx.customer.example)
        echo '{"domain":"pbx.customer.example","issuer":"CN=Test CA","not_before":"2026-02-01T00:00:00Z","not_after":"2026-11-30T00:00:00Z","days_left":-5,"sans":"DNS:pbx.customer.example"}';;
    *) exit 3;;
esac
SH);
chmod("$tmp/fake-sudo", 0755);
chmod("$tmp/fake-helper", 0755);
putenv("SSL_SUDO_BIN=$tmp/fake-sudo");
putenv("SSL_HELPER_BIN=$tmp/fake-helper");
$_SERVER['HTTPS'] = 'on';
require BASE_PATH . '/app/bootstrap.php';
$app = App\Core\App::getInstance(); $app->boot(); $db = $app->db();
foreach (require BASE_PATH . '/resources/config/schema.php' as $sql) { $db->exec($sql); }

$system = (new App\Services\SslManager())->publicState();
if (($system['certificate_expiry'] ?? '') !== '2026-12-31T00:00:00Z'
    || ($system['certificate_days_left'] ?? null) !== 24
    || ($system['issued_at'] ?? '') !== '2026-01-01T00:00:00Z') {
    throw new RuntimeException('System SSL certificate info was not merged.');
}
if (($system['status'] ?? '') !== 'active') {
    throw new RuntimeException('System SSL status is not active.');
}
$systemView = file_get_contents(BASE_PATH . '/themes/default/views/system/ssl.php');
if (!str_contains($systemView, 'partials/certificate-info.php')) {
    throw new RuntimeException('System SSL view does not render certificate info.');
}

$tid = $db->insert('tenants', ['name' => 'Tenant', 'context' => 'tenant', 'domain' => 'pbx.customer.example', 'contact_email' => 'admin@customer.example', 'enabled' => 1]);
$tenant = (new App\Services\TenantSslManager($tid))->publicState();
if (($tenant['status'] ?? '') !== 'active'
    || ($tenant['certificate_days_left'] ?? null) !== -5
    || ($tenant['certificate_expiry'] ?? '') !== '2026-11-30T00:00:00Z') {
    throw new RuntimeException('Tenant SSL certificate info was not merged.');
}
$partial = file_get_contents(BASE_PATH . '/themes/default/views/partials/certificate-info.php');
if (!str_contains($partial, 'Expired')) {
    throw new RuntimeException('Certificate info partial does not flag expired certificates.');
}
$tenantView = file_get_contents(BASE_PATH . '/themes/default/views/tenants/ssl.php');
if (!str_contains($tenantView, 'partials/certificate-info.php')) {
    throw new RuntimeException('Tenant SSL view does not render certificate info.');
}
@unlink("$tmp/fake-sudo"); @unlink("$tmp/fake-helper"); @rmdir($tmp);
echo "SSL info smoke checks passed.\n";
