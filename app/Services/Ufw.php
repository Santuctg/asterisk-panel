<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;

/** Thin wrapper that runs the restricted asterisk-panel-firewall helper. */
final class Ufw
{
    /** @return array{0: string, 1: ?string} output and error */
    public static function run(string $verb, array $args = []): array
    {
        $helper = (string) Config::get('security.firewall_helper', '/usr/local/sbin/asterisk-panel-firewall');
        $sudo = (string) Config::get('security.sudo', '/usr/bin/sudo');
        if (!is_executable($helper) || !is_executable($sudo) || !function_exists('proc_open')) {
            return ['', 'Firewall helper is not installed. Run: sudo bash ' . BASE_PATH . '/scripts/install-firewall-helper.sh'];
        }
        $pipes = [];
        $process = @proc_open(
            array_merge([$sudo, '-n', $helper, $verb], $args),
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            return ['', 'Unable to run the firewall helper.'];
        }
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        return $exit === 0
            ? [$stdout, null]
            : ['', trim($stderr !== '' ? $stderr : $stdout) ?: 'Firewall command failed.'];
    }

    /** A valid IPv4 address or CIDR; empty string means invalid. */
    public static function validCidr(string $spec): string
    {
        $spec = trim($spec);
        if (!preg_match('/^(\d{1,3}(?:\.\d{1,3}){3})(?:\/(\d{1,2}))?$/', $spec, $m)) {
            return '';
        }
        foreach (explode('.', $m[1]) as $octet) {
            if ((int) $octet > 255) { return ''; }
        }
        if (isset($m[2]) && (int) $m[2] > 32) { return ''; }
        return $spec;
    }
}
