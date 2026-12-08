<?php

declare(strict_types=1);

namespace App\Services\Asterisk;

use App\Core\App;
use App\Core\Config;

/** Global SIP transport settings shared by every tenant. */
final class SipPort
{
    public const DEFAULT = 5060;
    public const TCP_DEFAULT = 5060;
    public const TLS_DEFAULT = 5061;
    public const TLS_CERT = '/etc/asterisk/keys/asterisk-panel.crt';
    public const TLS_KEY = '/etc/asterisk/keys/asterisk-panel.key';

    public static function valid(string $port): bool
    {
        if (!preg_match('/^[0-9]{1,5}$/D', $port)) {
            return false;
        }
        $number = (int) $port;
        // RTP uses the default 10000–20000 UDP range on this installation.
        return $number >= 1024 && $number <= 65535 && ($number < 10000 || $number > 20000);
    }

    public static function configured(): int
    {
        $value = self::value('sip_udp_port');
        $port = $value === false ? (string) Config::get('asterisk.sip_port', self::DEFAULT) : (string) $value;
        return self::valid($port) ? (int) $port : self::DEFAULT;
    }

    /** The port a tenant's phones use: settings override, tenants.sip_port column, then global. */
    public static function tenantPort(?int $tenantId, string $protocol = 'udp'): int
    {
        if ($tenantId !== null && $tenantId > 0) {
            $settings = self::forTenant($tenantId);
            if ((int) ($settings[$protocol . '_port'] ?? 0) > 0 && empty($settings['inherited'][$protocol . '_port'])) {
                return (int) $settings[$protocol . '_port'];
            }
            // Fall back to the tenants-table port (instance provisioning path).
            try {
                $column = match ($protocol) {
                    'tcp' => 'sip_tcp_port',
                    'tls' => 'sip_tls_port',
                    default => 'sip_port',
                };
                $value = App::getInstance()->db()->scalar("SELECT {$column} FROM tenants WHERE id = ?", [$tenantId]);
                if ((string) ($value ?? '') !== '' && self::valid((string) $value)) {
                    return (int) $value;
                }
            } catch (\Throwable) {
                // Older schema without the column.
            }
        }
        return self::configured();
    }

    /**
     * Global SIP transport settings (the defaults inherited by tenants).
     *
     * @return array<string, mixed>
     */
    public static function settings(): array
    {
        $tcp = self::value('sip_tcp_port');
        $tls = self::value('sip_tls_port');
        return [
            'udp_port' => self::configured(),
            'tcp_enabled' => self::enabled('sip_tcp_enabled', true),
            'tcp_port' => self::valid((string) $tcp) ? (int) $tcp : self::TCP_DEFAULT,
            'tls_enabled' => self::enabled('sip_tls_enabled', true),
            'tls_port' => self::valid((string) $tls) ? (int) $tls : self::TLS_DEFAULT,
            'tls_cert' => self::TLS_CERT,
            'tls_key' => self::TLS_KEY,
        ];
    }

    /** Effective settings for a tenant: tenant overrides fall back to globals. */
    public static function forTenant(?int $tenantId): array
    {
        $defaults = self::settings();
        $defaults['inherited'] = [
            'udp_port' => true, 'tcp_enabled' => true, 'tcp_port' => true,
            'tls_enabled' => true, 'tls_port' => true,
        ];
        if ($tenantId === null || $tenantId <= 0) {
            return $defaults;
        }
        // The tenants.sip_port column is authoritative for UDP (single source
        // of truth with ConfigGenerator/provisioning); the settings override
        // for UDP was a second source that could contradict it.
        try {
            $db = App::getInstance()->db();
            $columnPort = $db->scalar('SELECT sip_port FROM tenants WHERE id = ?', [$tenantId]);
            if ((string) ($columnPort ?? '') !== '') {
                $defaults['udp_port'] = (int) $columnPort;
                $defaults['inherited']['udp_port'] = false;
                unset($keys['sip_udp_port']);
            }
        } catch (\Throwable) {
            // Older schema without the column.
        }
        $keys = ['sip_tcp_enabled' => 'tcp_enabled',
                 'sip_tcp_port' => 'tcp_port', 'sip_tls_enabled' => 'tls_enabled',
                 'sip_tls_port' => 'tls_port'];
        try {
            $db = App::getInstance()->db();
            foreach ($keys as $key => $field) {
                $value = $db->scalar(
                    'SELECT value FROM settings WHERE tenant_id = ? AND `key` = ? ORDER BY id DESC LIMIT 1',
                    [$tenantId, $key]
                );
                if ($value === false || $value === null || $value === '') {
                    $defaults['inherited'][$field] = true;
                    continue;
                }
                unset($defaults['inherited'][$field]);
                if (str_ends_with($field, '_enabled')) {
                    $defaults[$field] = (string) $value === '1';
                } else {
                    $defaults[$field] = (int) $value;
                }
            }
        } catch (\Throwable) {
            // Use the inherited values when the settings table is unavailable.
        }
        return $defaults;
    }

    private static function value(string $key): mixed
    {
        try {
            return App::getInstance()->db()->scalar(
                'SELECT value FROM settings WHERE tenant_id IS NULL AND `key` = ? ORDER BY id DESC LIMIT 1',
                [$key]
            );
        } catch (\Throwable) {
            return false;
        }
    }

    private static function enabled(string $key, bool $default): bool
    {
        $value = self::value($key);
        return $value === false ? $default : (string) $value === '1';
    }

    public static function managed(string $configDir): bool
    {
        $base = rtrim($configDir, '/') . '/pjsip_base.conf';
        return is_readable($base)
            && str_contains((string) file_get_contents($base), '#include asterisk_panel/pjsip_port.conf');
    }
}
