#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Create and start a tenant's own Asterisk instance.
 *
 * Usage: sudo php scripts/install-asterisk-instance.php TENANT_ID [--no-start]
 */

define('BASE_PATH', dirname(__DIR__));
define('PUBLIC_PATH', BASE_PATH . '/public');
require BASE_PATH . '/app/bootstrap.php';

if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
    fwrite(STDERR, "Run this script as root (sudo).\n");
    exit(1);
}

$tenantId = 0;
$start = true;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--no-start') { $start = false; continue; }
    if ($arg === '-h' || $arg === '--help') {
        echo "Usage: sudo php scripts/install-asterisk-instance.php TENANT_ID [--no-start]\n";
        exit(0);
    }
    if (ctype_digit($arg) && $tenantId === 0) { $tenantId = (int) $arg; continue; }
    fwrite(STDERR, "Unexpected argument: {$arg}\n");
    exit(2);
}
if ($tenantId <= 0) {
    fwrite(STDERR, "A tenant id is required.\n");
    exit(2);
}

/** @param list<string> $command */
function run(array $command): string
{
    $pipes = [];
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to run: ' . $command[0]);
    }
    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($process) !== 0) {
        throw new RuntimeException(trim($output) ?: 'Command failed: ' . implode(' ', $command));
    }
    return $output;
}

$app = App\Core\App::getInstance();
$app->boot();
$db = $app->db();
$tenant = $db->one('SELECT * FROM tenants WHERE id = ?', [$tenantId]);
if (!$tenant) {
    fwrite(STDERR, "Tenant {$tenantId} not found.\n");
    exit(1);
}

App\Services\Asterisk\AsteriskInstance::ensureForTenant($tenantId);
$instance = App\Services\Asterisk\AsteriskInstance::forTenant($tenantId);
if ($instance->isLegacy()) {
    fwrite(STDERR, "Tenant {$tenantId} is served by the legacy Asterisk instance; nothing to provision.\n");
    exit(1);
}
// ensureForTenant may have assigned a SIP port.
$tenant = $db->one('SELECT * FROM tenants WHERE id = ?', [$tenantId]);

$provisioner = new App\Services\Asterisk\InstanceProvisioner($instance, $tenant);
foreach ($provisioner->provision() as $file) {
    echo "wrote {$file}\n";
}

(new App\Services\Asterisk\ConfigGenerator($instance))->generateAll();
run(['chown', '-R', 'www-data:asterisk', $instance->configDir()]);
run(['find', $instance->configDir(), '-type', 'd', '-exec', 'chmod', '2775', '{}', '+']);
run(['find', $instance->configDir(), '-type', 'f', '-exec', 'chmod', '0640', '{}', '+']);
echo "generated panel configuration in {$instance->configDir()}\n";

run(['systemctl', 'daemon-reload']);
if ($start) {
    // Never abort the run just because the unit was not loaded yet.
    @shell_exec('systemctl reset-failed ' . escapeshellarg($provisioner->serviceName()) . ' 2>/dev/null');
    try {
        run(['systemctl', 'enable', '--now', $provisioner->serviceName()]);
    } catch (Throwable $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
    }
    // Starting is not the same as staying up: surface the journal instead of
    // reporting success for a crash-looping instance.
    $active = trim((string) shell_exec('systemctl is-active ' . escapeshellarg($provisioner->serviceName()) . ' 2>/dev/null'));
    if ($active !== 'active') {
        fwrite(STDERR, "{$provisioner->serviceName()} did not stay running (state: {$active}).\n");
        fwrite(STDERR, (string) shell_exec('journalctl -u ' . escapeshellarg($provisioner->serviceName()) . ' -n 30 --no-pager 2>&1'));
        exit(1);
    }
    echo "started {$provisioner->serviceName()}\n";
}

$ufwStatus = (string) @shell_exec('ufw status 2>/dev/null');
if (str_contains($ufwStatus, 'Status: active')) {
    $defaults = App\Services\Asterisk\SipPort::settings();
    $ports = [
        'udp' => (int) ($tenant['sip_port'] ?: $defaults['udp_port']),
        'tcp' => (int) ($tenant['sip_tcp_port'] ?: $defaults['tcp_port']),
        'tls' => (int) ($tenant['sip_tls_port'] ?: $defaults['tls_port']),
    ];
    foreach ($ports as $protocol => $port) {
        run(['ufw', 'allow', $port . '/' . $protocol, 'comment', 'Asterisk Panel tenant ' . $tenant['context']]);
    }
    [$rtpStart, $rtpEnd] = $instance->rtpRange();
    run(['ufw', 'allow', $rtpStart . ':' . $rtpEnd . '/udp', 'comment', 'Asterisk Panel tenant ' . $tenant['context'] . ' RTP']);
    echo "opened tenant SIP and RTP ports in ufw\n";
}

echo "Tenant {$tenantId} Asterisk instance is ready ({$provisioner->serviceName()}).\n";
