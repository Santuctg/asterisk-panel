<?php

declare(strict_types=1);

// Run: php tests/release-version-smoke.php
define('BASE_PATH', dirname(__DIR__));

$config = require BASE_PATH . '/resources/config/app.php';
$actual = (string) ($config['version'] ?? '');
$expected = '1.4.44';

if ($actual !== $expected) {
    throw new RuntimeException("FAIL: application version is {$actual}; expected {$expected}");
}

// Releases must tag themselves: the updater refuses a version whose tag is
// missing from origin, and forgetting the manual tag broke updates repeatedly.
$workflow = BASE_PATH . '/.github/workflows/release-tag.yml';
if (!is_file($workflow)) {
    throw new RuntimeException('FAIL: release tag workflow is missing');
}
$workflowText = (string) file_get_contents($workflow);
foreach (['resources/config/app.php', 'git tag', 'git push origin'] as $needle) {
    if (!str_contains($workflowText, $needle)) {
        throw new RuntimeException("FAIL: release tag workflow does not contain {$needle}");
    }
}
$updateHelper = (string) file_get_contents(BASE_PATH . '/scripts/update-helper.sh');
if (!str_contains($updateHelper, 'was not found on origin')) {
    throw new RuntimeException('FAIL: update helper lost its missing-tag error');
}

echo "PASS: application version is {$expected}." . PHP_EOL;
