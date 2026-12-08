<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Config;
use App\Services\Asterisk\AsteriskInstance;
use App\Services\Asterisk\SipPort;

/**
 * Generates Kamailio routing data: tenant SIP realm -> Asterisk instance port.
 *
 * Only tenants with a domain and an enabled instance are routable; the proxy
 * fails closed for every other request.
 */
final class SipProxyManager
{
    public const DEFAULT = 5060;

    /** The phone port: saved global setting (default 5060), applied to the proxy. */
    public static function LISTEN_PORT(): int
    {
        try {
            $port = (int) App::getInstance()->db()->scalar(
                "SELECT value FROM settings WHERE tenant_id IS NULL AND `key` = 'sip_udp_port' ORDER BY id DESC LIMIT 1"
            );
        } catch (\Throwable) {
            $port = 0;
        }
        return ($port >= 1024 && $port <= 65535) ? $port : self::DEFAULT;
    }
    /** Port offset for a tenant's internal Asterisk listener (auto-assigned). */
    public const INTERNAL_BASE = 5070;

    /**
     * Internal Asterisk listener for a tenant: unique, never a proxy port.
     * Stored in tenants.sip_port so ConfigGenerator keeps using it.
     */
    public static function internalPort(int $tenantId, ?int $assigned = null): int
    {
        // Deterministic internal ports, allocated in tenant-id order: start
        // at 5070, skip proxy listeners and ports claimed by lower-numbered
        // tenants, so every tenant gets a unique internal listener.
        $db = App::getInstance()->db();
        $claimed = self::proxyPorts();
        try {
            foreach ($db->all(
                'SELECT id, sip_port FROM tenants WHERE id < ? AND sip_port IS NOT NULL ORDER BY id',
                [$tenantId]
            ) as $row) {
                // Lower-numbered tenants claimed their derived port first.
                $claimed[] = self::internalPort((int) $row['id'], null);
            }
        } catch (\Throwable) {
            // Fall through to the deterministic default below.
        }
        $port = self::INTERNAL_BASE + $tenantId;
        while (in_array($port, $claimed, true) || !SipPort::valid((string) $port)) {
            $port++;
        }
        return $port;
    }

    /** Every port the proxy must listen on: the shared default + tenant web ports. */
    public static function proxyPorts(): array
    {
        $ports = [self::LISTEN_PORT()];
        try {
            foreach (App::getInstance()->db()->all('SELECT DISTINCT sip_port FROM tenants WHERE sip_port IS NOT NULL AND enabled = 1') as $row) {
                $port = (int) $row['sip_port'];
                if ($port > 0 && !in_array($port, $ports, true)) {
                    $ports[] = $port;
                }
            }
        } catch (\Throwable) {
            // Older schema: just the default listener.
        }
        return $ports;
    }

    /**
     * @return array<string, array{tenant_id: int, port: int, instance: string}>
     */
    public static function routes(?int $tenantId = null): array
    {
        $db = App::getInstance()->db();
        $routes = [];

        // The shared/legacy instance keeps serving tenants without their own
        // instance row: route their domains to its port.
        $legacyPort = SipPort::configured();
        $sql = 'SELECT t.id, t.domain FROM tenants t WHERE t.enabled = 1 AND t.domain IS NOT NULL AND t.domain <> ""
                AND t.id NOT IN (SELECT tenant_id FROM asterisk_instances WHERE enabled = 1 AND tenant_id IS NOT NULL)';
        $params = [];
        if ($tenantId !== null) {
            $sql .= ' AND t.id = ?';
            $params[] = $tenantId;
        }
        $sql .= ' ORDER BY t.id';
        foreach ($db->all($sql, $params) as $row) {
            $routes[strtolower(trim((string) $row['domain']))] = [
                'tenant_id' => (int) $row['id'],
                'port'      => $legacyPort,
                'instance'  => 'asterisk',
            ];
        }

        $sql = 'SELECT t.id, t.domain, t.sip_port FROM tenants t WHERE t.enabled = 1 AND t.domain IS NOT NULL AND t.domain <> ""';
        $params = [];
        if ($tenantId !== null) {
            $sql .= ' AND t.id = ?';
            $params[] = $tenantId;
        }
        $sql .= ' ORDER BY t.id';
        foreach ($db->all($sql, $params) as $row) {
            $domain = strtolower(trim((string) $row['domain']));
            if ($domain === '' || isset($routes[$domain])) {
                continue;
            }
            $instance = AsteriskInstance::forTenant((int) $row['id']);
            if ($instance->isLegacy()) {
                continue;
            }
            // The internal port is always derived (5070 + id); the web port
            // concept no longer exists.
            $port = self::internalPort((int) $row['id']);
            $routes[$domain] = [
                'tenant_id' => (int) $row['id'],
                'port'      => $port,
                'instance'  => $instance->serviceName(),
            ];
        }
        return $routes;
    }

    /** @return array<string, array{tenant_id: int, port: int, instance: string}> */
    public static function routesForTenant(int $tenantId): array
    {
        // A tenant's own proxy instance must still know about the other
        // tenants for fail-closed comparisons; only its own route is used.
        return self::routes();
    }

    /** @param array<string, array{port: int}> $routes */
    public static function renderRoutes(array $routes): string
    {
        $out = ";; Generated by Asterisk Panel - do not edit by hand.\n";
        $out .= "; SIP domain -> Asterisk instance\n";
        foreach ($routes as $domain => $info) {
            $out .= sprintf(
                "%s => 127.0.0.1:%d\n",
                strtolower((string) $domain),
                (int) ($info['port'] ?? 0)
            );
        }
        return $out;
    }

    /** Full kamailio.cfg: listeners on every proxy port + generated tenant route table. */
    public static function kamailioConfig(string $routes): string
    {
        $listeners = ['listen=udp:0.0.0.0:' . self::LISTEN_PORT()];
        foreach (array_diff(self::proxyPorts(), [self::LISTEN_PORT()]) as $port) {
            $listeners[] = "listen=udp:0.0.0.0:{$port}";
        }
        $listenBlock = implode("\n", $listeners);

        // Turn the generated "domain => port" lines into fail-closed branches.
        $branches = [];
        foreach (preg_split('/\R/', $routes) ?: [] as $line) {
            if (!preg_match('/^([a-z0-9.-]+)\s*=>\s*127\.0\.0\.1:(\d{1,5})$/', trim($line), $m)) {
                continue;
            }
            $domain = addcslashes($m[1], '\\"');
            $branches[] = "    if (\$var(tenant_domain) == \"{$domain}\") {\n"
                . "        \$du = \"sip:127.0.0.1:{$m[2]}\";\n"
                . "    } else";
        }
        $chain = $branches !== []
            ? implode(' ', $branches) . " {\n" . "        # Unknown domain: fail closed.\n" . "        sl_send_reply(\"404\", \"Unknown tenant domain\");\n        exit;\n    }"
            : " {\n        sl_send_reply(\"404\", \"Unknown tenant domain\");\n        exit;\n    }";

        return <<<CFG
#!KAMAILIO
#
# Generated by Asterisk Panel. Phones register on the shared port and are
# forwarded to their tenant's Asterisk instance by SIP domain.
#
debug=2
memdbg=4
log_stderror=no
{$listenBlock}
port=5060
mhomed=0

loadmodule "tm.so"
loadmodule "sl.so"
loadmodule "rr.so"
loadmodule "maxfwd.so"
loadmodule "textops.so"
loadmodule "pv.so"

route {
    if (!mf_process_maxfwd_header("10")) {
        sl_send_reply("483", "Too Many Hops");
        exit;
    }
    if (is_method("OPTIONS")) {
        sl_send_reply("200", "OK");
        exit;
    }
    record_route();
    route(PANEL_TENANT);
}

# Route to tenant Asterisk by the domain in the Request-URI.
route[PANEL_TENANT] {
    # \$rd is already the Request-URI domain (no scheme, no user part).
    \$var(tenant_domain) = \$rd;

    # Generated domain -> instance-port table.
{$chain}
    t_relay();
}
CFG;
    }
}
