<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Flash;
use App\Core\Request;
use App\Core\Response;
use App\Services\Asterisk\SipPort;
use App\Services\SipProxyManager;

/** System -> Firewall: manage UFW rules for the panel's ports. Superadmin only. */
final class FirewallController extends BaseController
{
    private const ACTIONS = ['allow', 'deny', 'delete-allow', 'delete-deny'];

    public function index(Request $request): Response
    {
        if (!$this->app->auth()->isSuperAdmin()) {
            return Response::text('Forbidden', 403);
        }
        [$status, $error] = $this->run('status');
        return $this->view('system/firewall', [
            'status'  => $status,
            'error'   => $error,
            'enabled' => $error === null && str_contains((string) $status, 'Status: active'),
            'requiredPorts' => $this->requiredPorts(),
            'rules'   => self::parseRules((string) $status),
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

    public function toggle(Request $request): Response
    {
        if (!$this->app->auth()->isSuperAdmin()) {
            return Response::text('Forbidden', 403);
        }
        $error = $this->runRule($request->str('action'), $request->str('port'), $request->str('proto', 'udp'));
        if ($error === null) {
            Flash::success('Firewall rule applied: ' . $request->str('action') . ' ' . $request->str('port') . '/' . $request->str('proto', 'udp'));
        } else {
            Flash::error($error);
        }
        return Response::redirect('/system/firewall');
    }

    /** Validate and run one rule change; null on success, error text on failure. */
    private function runRule(string $action, string $spec, string $proto): ?string
    {
        if (!in_array($action, self::ACTIONS, true)
            || !preg_match('/^\d{1,5}(:\d{1,5})?$/', $spec)
            || !in_array($proto, ['udp', 'tcp'], true)) {
            return 'Invalid firewall request.';
        }
        $port = (int) explode(':', $spec)[0];
        if ($port < 1024) {
            return 'Ports below 1024 are protected and managed over SSH only.';
        }
        if (str_contains($spec, ':')) {
            [$start, $end] = array_map('intval', explode(':', $spec));
            if ($start > $end) {
                return 'Range start must not exceed its end.';
            }
        }
        $verb = $action . (str_contains($spec, ':') ? '-range' : '-port');
        [, $error] = $this->run($verb, [$spec, $proto]);
        return $error;
    }

    /** Turn UFW on (management ports auto-allowed first) or off. */
    public function power(Request $request): Response
    {
        if (!$this->app->auth()->isSuperAdmin()) {
            return Response::text('Forbidden', 403);
        }
        $verb = $request->str('state') === 'on' ? 'enable' : 'disable';
        [$output, $error] = $this->run($verb);
        $error === null
            ? Flash::success($verb === 'enable' ? 'Firewall enabled. SSH and web access were protected first.' : 'Firewall disabled.')
            : Flash::error('Firewall change failed: ' . $error);
        return Response::redirect('/system/firewall');
    }

    /** Parse `ufw status` output into [spec, action] rows (v4 only). */
    public static function parseRules(string $status): array
    {
        $rules = [];
        foreach (preg_split('/\R/', $status) ?: [] as $line) {
            if (str_contains($line, '(v6)')) { continue; }
            if (!preg_match('/^(\S+)\s+(ALLOW|DENY|LIMIT|REJECT)\s+/', $line, $m)) { continue; }
            $rules[] = ['spec' => $m[1], 'action' => $m[2]];
        }
        return $rules;
    }

    /** Ports below 1024 (SSH/web) are system-managed and never editable here. */
    public static function isProtected(string $spec): bool
    {
        $port = (int) explode('/', explode(':', $spec)[0])[0];
        return $port < 1024;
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

    /** @return array{0: string, 1: ?string} output and error */
    private function run(string $verb, array $args = []): array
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
}
