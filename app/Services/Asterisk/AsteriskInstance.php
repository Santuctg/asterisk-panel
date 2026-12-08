<?php

declare(strict_types=1);

namespace App\Services\Asterisk;

use App\Core\App;
use App\Core\Config;

/**
 * One Asterisk process per tenant.
 *
 * Without a row (or when the row is disabled) the panel keeps using the
 * legacy local instance from config, so single-instance installs are
 * unaffected.
 */
final class AsteriskInstance
{
    public const DEFAULT_AMI_PORT = 5038;
    public const DEFAULT_HTTP_PORT = 8088;

    /** @param array<string,mixed> $data */
    private function __construct(private array $data)
    {
    }

    /** Resolve the instance serving a tenant, falling back to the legacy one. */
    public static function forTenant(?int $tenantId): self
    {
        if ($tenantId !== null && $tenantId > 0) {
            try {
                $row = App::getInstance()->db()->one(
                    'SELECT * FROM asterisk_instances WHERE tenant_id = ? AND enabled = 1',
                    [$tenantId]
                );
                if (is_array($row)) {
                    return new self($row);
                }
            } catch (\Throwable) {
                // Older schema: fall back to the legacy instance.
            }
        }
        return self::legacy();
    }

    public static function legacy(): self
    {
        return new self([
            'legacy'     => 1,
            'config_dir' => (string) Config::get('asterisk.config_dir', '/etc/asterisk/asterisk_panel'),
            'ami_host'   => (string) Config::get('asterisk.ami.host', '127.0.0.1'),
            'ami_port'   => (int) Config::get('asterisk.ami.port', self::DEFAULT_AMI_PORT),
            'ami_user'   => (string) Config::get('asterisk.ami.username', 'admin'),
            'ami_secret' => (string) Config::get('asterisk.ami.secret', 'change-me'),
            'http_port'  => (int) Config::get('asterisk.http_port', self::DEFAULT_HTTP_PORT),
            'rtp_start'  => (int) Config::get('asterisk.rtp_start', 10000),
            'rtp_end'    => (int) Config::get('asterisk.rtp_end', 20000),
        ]);
    }

    /** Create the instance row for a tenant when it does not exist yet. */
    public static function ensureForTenant(int $tenantId): void
    {
        $db = App::getInstance()->db();
        $tenant = $db->one('SELECT context, sip_port FROM tenants WHERE id = ?', [$tenantId]);
        if (!$tenant) {
            throw new \RuntimeException('Tenant not found for its Asterisk instance.');
        }
        // Repair the port even when the instance row already exists: an
        // instance can never share the main listener or run without one.
        $sipPort = (int) ($tenant['sip_port'] ?? 0);
        if ($sipPort <= 0 || in_array($sipPort, self::reservedSipPorts(), true) || !SipPort::valid((string) $sipPort)) {
            $db->update('tenants', $tenantId, [
                'sip_port'   => self::freeSipPort($tenantId),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
        }
        if ((int) $db->scalar('SELECT COUNT(*) FROM asterisk_instances WHERE tenant_id = ?', [$tenantId]) > 0) {
            return;
        }
        $context = preg_replace('/[^A-Za-z0-9_-]/', '_', (string) $tenant['context']) ?: 'tenant';
        $rtpStart = 20000 + $tenantId * 2000;
        $db->insert('asterisk_instances', [
            'tenant_id'    => $tenantId,
            'config_dir'   => '/etc/asterisk/tenants/' . $context . '/asterisk_panel',
            'ami_host'     => '127.0.0.1',
            'ami_port'     => self::DEFAULT_AMI_PORT + $tenantId,
            'ami_user'     => 'asterisk-panel',
            'ami_secret'   => bin2hex(random_bytes(16)),
            'http_port'    => self::DEFAULT_HTTP_PORT + $tenantId,
            'rtp_start'    => $rtpStart,
            'rtp_end'      => $rtpStart + 1999,
            'service_name' => 'asterisk@' . $context,
            'legacy'       => 0,
            'enabled'      => 1,
            'created_at'   => date('Y-m-d H:i:s'),
        ]);
    }

    public function id(): int
    {
        return (int) ($this->data['id'] ?? 0);
    }

    /** Ports an isolated instance must never claim: the standard ones plus the shared listeners. */
    private static function reservedSipPorts(): array
    {
        $settings = SipPort::settings();
        return array_values(array_unique([
            5060, 5061,
            (int) $settings['udp_port'], (int) $settings['tcp_port'], (int) $settings['tls_port'],
        ]));
    }

    /** First SIP port not used by the shared listener, the standard ports or another tenant. */
    private static function freeSipPort(int $tenantId): int
    {
        $db = App::getInstance()->db();
        $reserved = self::reservedSipPorts();
        for ($port = max(1024, 5060 + $tenantId); $port <= 65535; $port++) {
            if (in_array($port, $reserved, true) || !SipPort::valid((string) $port)) {
                continue;
            }
            if ((int) $db->scalar('SELECT COUNT(*) FROM tenants WHERE sip_port = ?', [$port]) === 0) {
                return $port;
            }
        }
        throw new \RuntimeException('No free SIP port is available for the tenant instance.');
    }

    public function tenantId(): ?int
    {
        $id = (int) ($this->data['tenant_id'] ?? 0);
        return $id > 0 ? $id : null;
    }

    public function isLegacy(): bool
    {
        return (int) ($this->data['legacy'] ?? 0) === 1;
    }

    public function configDir(): string
    {
        return rtrim((string) ($this->data['config_dir'] ?? ''), '/');
    }

    /** Asterisk's astetcdir for this instance (the parent of the managed dir). */
    public function rootDir(): string
    {
        return dirname($this->configDir());
    }

    public function httpPort(): int
    {
        return (int) ($this->data['http_port'] ?? self::DEFAULT_HTTP_PORT);
    }

    public function serviceName(): string
    {
        return (string) ($this->data['service_name'] ?? 'asterisk');
    }

    /** @return array{host: string, port: int, username: string, secret: string, timeout: int} */
    public function ami(): array
    {
        return [
            'host'     => (string) ($this->data['ami_host'] ?? '127.0.0.1'),
            'port'     => (int) ($this->data['ami_port'] ?? self::DEFAULT_AMI_PORT),
            'username' => (string) ($this->data['ami_user'] ?? 'admin'),
            'secret'   => (string) ($this->data['ami_secret'] ?? ''),
            'timeout'  => (int) Config::get('asterisk.ami.timeout', 8),
        ];
    }

    /** @return array{0: int, 1: int} */
    public function rtpRange(): array
    {
        return [
            (int) ($this->data['rtp_start'] ?? 10000),
            (int) ($this->data['rtp_end'] ?? 20000),
        ];
    }
}
