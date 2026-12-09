<?php
declare(strict_types=1);

$check = static function (bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo "PASS: {$label}\n";
};

$code = file_get_contents(__DIR__ . '/../scripts/asterisk-restart-helper.sh');
$check(!str_contains($code, 'kamailio'), 'Restart helper has no Kamailio references');
$check(!str_contains($code, 'Kamailio'), 'Restart helper has no Kamailio references (case-insensitive)');
$check(str_contains($code, 'systemctl restart asterisk'), 'Restart helper still restarts Asterisk');

echo "Restart helper smoke checks passed.\n";
