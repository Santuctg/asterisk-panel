<?php

declare(strict_types=1);

namespace App\Services\Asterisk;

use App\Core\Config;

/**
 * Regenerates and reloads configuration for the single shared Asterisk
 * instance.
 *
 * Every tenant is rendered into the legacy instance; the SIP proxy is
 * gone, so there is nothing else to keep in sync.
 */
final class ConfigApplier
{
    /**
     * @return array<string, array{files: list<string>, online: bool, needsRestart: bool, restarted: bool}> keyed by instance service name
     */
    public function apply(string $feature = 'all'): array
    {
        $instance = AsteriskInstance::legacy();

        $generator = new ConfigGenerator($instance);
        $files = $feature === 'all' ? $generator->generateAll() : $generator->generateFor($feature);

        // PJSIP transports cannot rebind on reload: when this apply actually
        // changes the generated port file, the instance needs a restart.
        $needsRestart = in_array('pjsip_port.conf', $files, true);

        $online = false;
        $restarted = false;
        try {
            $ami = new AmiClient($instance);
            if ($ami->connect()) {
                (new AsteriskManager($ami))->reloadManaged();
                $online = true;
            }
        } catch (\Throwable) {
            // A dead instance must not fail the apply.
        }

        $results = [
            $instance->serviceName() => [
                'files' => $files, 'online' => $online, 'needsRestart' => $needsRestart,
                'restarted' => $restarted,
            ],
        ];

        // Transports cannot rebind on reload: restart the instance
        // through the restricted helper, when it is installed.
        if ($needsRestart) {
            $restarted = $this->restartInstances();
            $results[$instance->serviceName()]['restarted'] = $restarted;
            $results[$instance->serviceName()]['needsRestart'] = !$restarted;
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
