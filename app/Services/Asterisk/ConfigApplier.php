<?php

declare(strict_types=1);

namespace App\Services\Asterisk;

use App\Core\App;
use App\Core\Config;
use App\Services\SipProxyManager;

/**
 * Regenerates and reloads configuration for every Asterisk instance.
 *
 * The shared/legacy instance renders every tenant; a tenant's own instance
 * renders only that tenant. One unreachable instance never blocks the others.
 */
final class ConfigApplier
{
    /**
     * @return array<string, array{files: list<string>, online: bool, needsRestart: bool}> keyed by instance service name
     */
    public function apply(string $feature = 'all'): array
    {
        $db = App::getInstance()->db();
        $results = [];
        $seen = [];
        foreach ($db->all('SELECT id FROM tenants WHERE enabled = 1 ORDER BY id') as $tenant) {
            $instance = AsteriskInstance::forTenant((int) $tenant['id']);
            $key = $instance->isLegacy() ? 'legacy' : 'instance-' . $instance->id();
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $generator = new ConfigGenerator($instance);
            $files = $feature === 'all' ? $generator->generateAll() : $generator->generateFor($feature);

            // Keep the shared SIP proxy's routing table and listeners current.
            $kamailioChanged = false;
            try {
                $routes = SipProxyManager::routes();
                $newRoutes = SipProxyManager::renderRoutes($routes);
                $newCfg = SipProxyManager::kamailioConfig($newRoutes);
                $oldRoutes = @file_get_contents('/etc/kamailio/tenant-routes.conf');
                $oldCfg = @file_get_contents('/etc/kamailio/kamailio.cfg');
                $kamailioChanged = ($oldRoutes !== $newRoutes) || ($oldCfg !== $newCfg);
                @file_put_contents('/etc/kamailio/tenant-routes.conf', $newRoutes);
                @file_put_contents('/etc/kamailio/kamailio.cfg', $newCfg);
            } catch (\Throwable) {
                // Kamailio is optional: a direct-port install has no config dir.
            }

            // PJSIP transports cannot rebind on reload: when the generated
            // port files are part of this apply, the instance needs a restart.
            // Kamailio also cannot rebind on reload when the SIP port changes.
            $needsRestart = in_array('pjsip_port.conf', $files, true) || $kamailioChanged;

            $online = false;
            $restarted = false;
            try {
                $ami = new AmiClient($instance);
                if ($ami->connect()) {
                    (new AsteriskManager($ami))->reloadManaged();
                    $online = true;
                }
            } catch (\Throwable) {
                // A dead instance must not block the others.
            }
            $results[$instance->serviceName()] = [
                'files' => $files, 'online' => $online, 'needsRestart' => $needsRestart,
                'restarted' => $restarted,
            ];
        }
        // Transports cannot rebind on reload: restart the affected instances
        // through the restricted helper, when it is installed.
        if ($needsAny = array_filter($results, static fn (array $r): bool => !empty($r['needsRestart']))) {
            $restarted = $this->restartInstances();
            foreach (array_keys($needsAny) as $name) {
                $results[$name]['restarted'] = $restarted;
                $results[$name]['needsRestart'] = !$restarted;
            }
        }
        return $results;
    }

    /** Restart Asterisk instances via the restricted helper; false when unavailable. */
    private function restartInstances(): bool
    {
        $helper = (string) Config::get('security.restart_helper', '/usr/local/sbin/asterisk-panel-restart');
        $sudo = (string) Config::get('security.sudo', '/usr/bin/sudo');
        if (!is_executable($helper) || !is_executable($sudo) || !function_exists('proc_open')) {
            return false;
        }
        $pipes = [];
        $process = @proc_open(
            [$sudo, '-n', $helper, 'all'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes
        );
        if (!is_resource($process)) {
            return false;
        }
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        return proc_close($process) === 0;
    }
}
