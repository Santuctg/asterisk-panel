<?php
declare(strict_types=1);

$check = static function (bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo "PASS: {$label}\n";
};

$check(!file_exists(__DIR__ . '/../app/Services/SipProxyManager.php'),
    'SipProxyManager.php deleted');
$check(!file_exists(__DIR__ . '/../app/Services/Asterisk/InstanceProvisioner.php'),
    'InstanceProvisioner.php deleted');
$check(!file_exists(__DIR__ . '/../scripts/install-sip-proxy.sh'),
    'install-sip-proxy.sh deleted');
$check(!file_exists(__DIR__ . '/../scripts/install-asterisk-instance.php'),
    'install-asterisk-instance.php deleted');

echo "Deletion smoke checks passed.\n";
