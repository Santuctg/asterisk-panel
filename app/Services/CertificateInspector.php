<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;

/**
 * Reads public certificate metadata through the allow-listed root helper.
 * The web user never touches /etc/letsencrypt itself.
 */
final class CertificateInspector
{
    private const DOMAIN_PATTERN = '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/';
    private const FIELDS = ['issuer', 'not_before', 'not_after', 'days_left', 'sans'];

    /** @return array<string, string|int> */
    public function inspect(string $domain): array
    {
        $domain = strtolower(rtrim(trim($domain), '.'));
        if ($domain === '' || !preg_match(self::DOMAIN_PATTERN, $domain)) {
            return [];
        }
        $sudo = (string) Config::get('ssl.sudo', '/usr/bin/sudo');
        $helper = (string) Config::get('ssl.helper', '/usr/local/sbin/asterisk-panel-ssl');
        if (!function_exists('proc_open') || !is_executable($sudo) || !is_executable($helper)) {
            return [];
        }

        $pipes = [];
        $process = @proc_open(
            [$sudo, '-n', $helper, 'inspect', $domain],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes
        );
        if (!is_resource($process)) {
            return [];
        }
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        if (proc_close($process) !== 0) {
            return [];
        }

        $decoded = json_decode(trim((string) $output), true);
        if (!is_array($decoded) || ($decoded['domain'] ?? '') !== $domain) {
            return [];
        }
        $info = [];
        foreach (self::FIELDS as $field) {
            $value = $decoded[$field] ?? null;
            if (is_string($value) || is_int($value)) {
                $info[$field] = $value;
            }
        }
        return $info;
    }
}
