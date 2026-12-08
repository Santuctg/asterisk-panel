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
    public const LISTEN_PORT = 5060;
    /** Port offset for a tenant's internal Asterisk listener (auto-assigned). */
    public const INTERNAL_BASE = 5070;

    /**
     * Internal Asterisk listener for a tenant: unique, never a proxy port.
     * Stored in tenants.sip_port so ConfigGenerator keeps using it.
     */
    public static function internalPort(int $tenantId, ?int $assigned = null): int
    {
        if ($assigned !== null && $assigned > 0
            && !in_array($assigned, self::proxyPorts(), true)) {
            return $assigned;
        }
        $db = App::getInstance()->db();
        $used = [];
        try {
            foreach ($db->all('SELECT sip_port FROM tenants WHERE sip_port IS NOT NULL') as $row) {
                $used[] = (int) $row['sip_port'];
            }
        } catch (\Throwable) {
            // Older schema: derive from the id.
        }
        $port = self::INTERNAL_BASE + $tenantId;
        while (in_array($port, $used, true) || in_array($port, self::proxyPorts(), true)) {
            $port++;
        }
        return $port;
    }

    /** Every port the proxy must listen on: the shared default + tenant web ports. */
    public static function proxyPorts(): array
    {
        $ports = [self::LISTEN_PORT];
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
        $legacyPort = (int) Config::get('asterisk.sip_port', SipPort::DEFAULT);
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
            $port = (int) ($row['sip_port'] ?? 0);
            // A port assigned in the web is a PROXY listener, not an Asterisk
            // port: the instance must use a unique internal port instead.
            $internal = self::internalPort((int) $row['id'], $port === self::LISTEN_PORT ? null : null);
            if (in_array($port, self::proxyPorts(), true) && $port !== $internal) {
                $port = $internal;
            }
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
        $listeners = ['listen=udp:0.0.0.0:' . self::LISTEN_PORT];
        foreach (array_diff(self::proxyPorts(), [self::LISTEN_PORT]) as $port) {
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
