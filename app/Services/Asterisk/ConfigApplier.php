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

            // Keep the shared SIP proxy's domain -> instance table current.
            try {
                @file_put_contents('/etc/kamailio/tenant-routes.conf',
                    SipProxyManager::renderRoutes(SipProxyManager::routes()));
            } catch (\Throwable) {
                // Kamailio is optional: a direct-port install has no config dir.
            }

            // PJSIP transports cannot rebind on reload: when the generated
            // port files are part of this apply, the instance needs a restart.
            $needsRestart = in_array('pjsip_port.conf', $files, true);

            $online = false;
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
            ];
        }
        return $results;
    }
}
