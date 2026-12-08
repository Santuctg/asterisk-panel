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
    private const VALID_ACTIONS = ['allow-port', 'delete-port', 'allow-range', 'delete-range'];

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
            if (is_array($spec)) {
                [$port, $proto] = $spec;
                if ($this->run('allow-port', [(string) $port, $proto])[1] === null) { $done++; }
            } else {
                [$range, $proto] = explode('|', $spec);
                if ($this->run('allow-range', [$range, $proto])[1] === null) { $done++; }
            }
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
        $action = $request->str('action');
        $port = $request->str('port');
        $proto = $request->str('proto', 'udp');
        if (!in_array($action, self::VALID_ACTIONS, true)
            || !preg_match('/^\d{1,5}$/', $port)
            || !in_array($proto, ['udp', 'tcp'], true)) {
            Flash::error('Invalid firewall request.');
            return Response::redirect('/system/firewall');
        }
        [$output, $error] = $this->run($action, [$port, $proto]);
        $error === null ? Flash::success('Firewall rule applied: ' . $action . ' ' . $port . '/' . $proto)
                        : Flash::error('Firewall change failed: ' . $error);
        return Response::redirect('/system/firewall');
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
