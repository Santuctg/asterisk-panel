<?php
declare(strict_types=1);
define('BASE_PATH', dirname(__DIR__));
define('PUBLIC_PATH', BASE_PATH . '/public');
$tmp = sys_get_temp_dir() . '/cert-inspector-' . getmypid();
@mkdir($tmp, 0700, true);
file_put_contents("$tmp/fake-sudo", "#!/usr/bin/env bash\nshift\nexec \"\$@\"\n");
file_put_contents("$tmp/fake-helper", <<<'SH'
#!/usr/bin/env bash
if [[ "${1:-}" == inspect && "${2:-}" == pbx.example.com ]]; then
    echo '{"domain":"pbx.example.com","subject":"CN=pbx.example.com","issuer":"CN=Test CA","not_before":"2026-01-01T00:00:00Z","not_after":"2026-12-31T00:00:00Z","days_left":24,"sans":"DNS:pbx.example.com"}'
    exit 0
fi
exit 3
SH);
chmod("$tmp/fake-sudo", 0755);
chmod("$tmp/fake-helper", 0755);
putenv("SSL_SUDO_BIN=$tmp/fake-sudo");
putenv("SSL_HELPER_BIN=$tmp/fake-helper");
require BASE_PATH . '/app/bootstrap.php';
App\Core\App::getInstance()->boot();

$inspector = new App\Services\CertificateInspector();
$info = $inspector->inspect('pbx.example.com');
if (($info['issuer'] ?? '') !== 'CN=Test CA'
    || ($info['days_left'] ?? null) !== 24
    || ($info['not_after'] ?? '') !== '2026-12-31T00:00:00Z') {
    throw new RuntimeException('Certificate inspector did not parse helper output.');
}
if ($inspector->inspect('../../etc') !== []) {
    throw new RuntimeException('Certificate inspector accepted an invalid domain.');
}
if ($inspector->inspect('missing.example.com') !== []) {
    throw new RuntimeException('Certificate inspector ignored a helper failure.');
}
@unlink("$tmp/fake-sudo"); @unlink("$tmp/fake-helper"); @rmdir($tmp);
echo "Certificate inspector smoke checks passed.\n";
