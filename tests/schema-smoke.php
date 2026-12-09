<?php
declare(strict_types=1);

$check = static function (bool $ok, string $label): void {
    if (!$ok) { throw new RuntimeException('FAIL: ' . $label); }
    echo 'PASS: ' . $label . PHP_EOL;
};

$schema = file_get_contents(__DIR__ . '/../resources/config/schema.php');
$check(!str_contains($schema, 'asterisk_instances'), 'Schema has no asterisk_instances table');

echo "Schema smoke checks passed.\n";
