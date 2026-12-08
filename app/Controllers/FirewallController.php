<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Flash;
use App\Core\Request;
use App\Core\Response;
use App\Services\Asterisk\SipPort;
use App\Services\SipProxyManager;
use App\Services\Ufw;

/** System -> Firewall: manage UFW rules and zones for the panel's ports. Superadmin only. */
final class FirewallController extends BaseController
{
    private const ACTIONS = ['allow', 'deny', 'delete-allow', 'delete-deny'];

    public function index(Request $request): Response
    {
        if (!$this->app->auth()->isSuperAdmin()) {
            return Response::text('Forbidden', 403);
        }
        [$status, $error] = $this->run('status');
        $db = $this->app->db();
        $editId = $request->int('edit', 0);
        $zones = $db->all('SELECT * FROM firewall_zones ORDER BY name');
        $rules = self::parseRules((string) $status);
        // Ports currently opened/blocked per zone, for the zone table.
        $zonePorts = [];
        foreach ($zones as $zone) {
            $cidrs = array_values(array_filter(preg_split('/\R/', (string) $zone['cidrs']) ?: []));
            $zonePorts[(int) $zone['id']] = array_values(array_filter(
                $rules,
                static fn (array $r): bool => in_array($r['from'], $cidrs, true)
            ));
        }
        return $this->view('system/firewall', [
            'status'  => $status,
            'error'   => $error,
            'enabled' => $error === null && str_contains((string) $status, 'Status: active'),
            'requiredPorts' => $this->requiredPorts(),
            'rules'   => $rules,
            'zones'   => $zones,
            'zonePorts' => $zonePorts,
            'editing' => $editId > 0 ? ($db->one('SELECT * FROM firewall_zones WHERE id = ?', [$editId]) ?? null) : null,
        ]);
    }

    public function apply(Request $request): Response
    {
        if (!$this->app->auth()->isSuperAdmin()) {
            return Response::text('Forbidden', 403);
        }
        $ports = $this->requiredPorts();
        $done = 0;
        foreach ($ports as $spec) {
            $error = is_array($spec)
                ? $this->runRule('allow', (string) $spec[0], $spec[1])
                : $this->runRule('allow', explode('|', $spec)[0], explode('|', $spec)[1]);
            if ($error === null) { $done++; }
        }
        if ($done === count($ports)) {
            Flash::success('Firewall rules opened for all panel ports.');
        } else {
            Flash::error('Some firewall rules could not be applied. Check the helper installation.');
        }
        return Response::redirect('/system/firewall');
    }

    public function toggle(Request $request): Response
    {
        if (!$this->app->auth()->isSuperAdmin()) {
            return Response::text('Forbidden', 403);
        }
        $from = trim($request->str('from'));
        $error = $this->runRule($request->str('action'), $request->str('port'), $request->str('proto', 'udp'), $from);
        if ($error === null) {
            Flash::success('Firewall rule applied: ' . $request->str('action') . ' ' . $request->str('port') . '/' . $request->str('proto', 'udp')
                . ($from !== '' && $from !== 'Anywhere' ? ' for ' . $from : ''));
        } else {
            Flash::error($error);
        }
        return Response::redirect('/system/firewall');
    }

    /** Add a manual rule: rule_action (allow|deny) on a port or range. */
    public function add(Request $request): Response
    {
        if (!$this->app->auth()->isSuperAdmin()) {
            return Response::text('Forbidden', 403);
        }
        $action = $request->str('rule_action');
        $spec = $request->str('rule_port');
        $proto = $request->str('rule_proto', 'udp');
        $error = $this->runRule($action, $spec, $proto);
        if ($error === null) {
            Flash::success('Firewall rule added: ' . $action . ' ' . $spec . '/' . $proto);
        } else {
            Flash::error($error);
        }
        return Response::redirect('/system/firewall');
    }

    /** Validate and run one rule change; null on success, error text on failure. */
    private function runRule(string $action, string $spec, string $proto, string $from = ''): ?string
    {
        if (!in_array($action, self::ACTIONS, true)
            || !preg_match('/^\d{1,5}(:\d{1,5})?$/', $spec)
            || !in_array($proto, ['udp', 'tcp'], true)) {
            return 'Invalid firewall request.';
        }
        if (str_contains($spec, ':')) {
            [$start, $end] = array_map('intval', explode(':', $spec));
            if ($start > $end) {
                return 'Range start must not exceed its end.';
            }
        }
        if ($from !== '' && $from !== 'Anywhere') {
            $from = Ufw::validCidr($from);
            if ($from === '') {
                return 'Invalid source address: use an IP or CIDR like 103.10.0.0/24.';
            }
            [, $error] = Ufw::run($action . '-from', [$from, $spec, $proto]);
            return $error;
        }
        $verb = $action . (str_contains($spec, ':') ? '-range' : '-port');
        [, $error] = Ufw::run($verb, [$spec, $proto]);
        return $error;
    }

    /** Parse `ufw status` output into [spec, action, from] rows (v4 only). */
    public static function parseRules(string $status): array
    {
        $rules = [];
        foreach (preg_split('/\R/', $status) ?: [] as $line) {
            if (str_contains($line, '(v6)')) { continue; }
            if (!preg_match('/^(\S+)\s+(ALLOW|DENY|LIMIT|REJECT)(?:\s+(?:IN|OUT))?\s+(\S+)/', $line, $m)) { continue; }
            $rules[] = ['spec' => $m[1], 'action' => $m[2], 'from' => $m[3]];
        }
        return $rules;
    }

    /** Ports below 1024 (SSH/web) get an extra lockout warning when deleted. */
    public static function isLowPort(string $spec): bool
    {
        $port = (int) explode('/', explode(':', $spec)[0])[0];
        return $port > 0 && $port < 1024;
    }

    /** The ports the panel needs open: proxy port, TCP/TLS, RTP range. */
    protected function requiredPorts(): array
    {
        $transports = SipPort::settings();
        $specs = [
            [SipProxyManager::LISTEN_PORT(), 'udp'],
        ];
        if (!empty($transports['tcp_enabled'])) {
            $specs[] = [(int) $transports['tcp_port'], 'tcp'];
        }
        if (!empty($transports['tls_enabled'])) {
            $specs[] = [(int) $transports['tls_port'], 'tcp'];
        }
        [$rtpStart, $rtpEnd] = $this->rtpRange();
        $specs[] = $rtpStart . ':' . $rtpEnd . '|udp';
        return $specs;
    }

    private function rtpRange(): array
    {
        return [(int) Config::get('asterisk.rtp_start', 10000), (int) Config::get('asterisk.rtp_end', 20000)];
    }

    private function run(string $verb, array $args = []): array
    {
        return Ufw::run($verb, $args);
    }
}
