<?php
declare(strict_types=1);

$check = static function (bool $ok, string $label): void {
    if (!$ok) { throw new RuntimeException('FAIL: ' . $label); }
    echo 'PASS: ' . $label . PHP_EOL;
};

$settings = file_get_contents(__DIR__ . '/../themes/default/views/system/settings.php');
$check(!str_contains($settings, 'Kamailio'), 'Settings view has no Kamailio references');
$check(!str_contains($settings, 'per-instance'), 'Settings view has no per-instance references');
$check(!str_contains($settings, 'SIP proxy'), 'Settings view has no SIP proxy references');

echo "UI copy smoke checks passed.\n";
