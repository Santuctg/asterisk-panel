<?php
declare(strict_types=1);

$check = static function (bool $ok, string $label): void {
    if (!$ok) { throw new RuntimeException('FAIL: ' . $label); }
    echo 'PASS: ' . $label . PHP_EOL;
};

$code = file_get_contents(__DIR__ . '/../app/Controllers/SystemController.php');
$check(!str_contains($code, 'kamailio'), 'SystemController has no Kamailio references');
$check(!str_contains($code, 'SipProxyManager'), 'SystemController has no SipProxyManager references');
$check(!str_contains($code, 'LISTEN_PORT'), 'SystemController no longer reads the old SIP listen port');
$check(!str_contains($code, 'oldSipPort'), 'settings save no longer captures the previous SIP port for a proxy restart');
$check(str_contains($code, "saveGlobalSetting('sip_udp_port'"), 'settings save still persists the global SIP UDP port');

echo "Settings save smoke checks passed.\n";
