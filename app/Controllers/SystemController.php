<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Flash;
use App\Core\Request;
use App\Core\Response;
use App\Services\Asterisk\SipPort;
use App\Services\UpdateService;

/**
 * System pages: live Asterisk status, "apply config", panel settings and
 * the audit log.
 */
final class SystemController extends BaseController
{
    /** GET /system/status */
    public function status(Request $request): Response
    {
        $isGlobal = $this->app->auth()->isSuperAdmin();
        $tenantId = $this->tenantId();
        $online  = false;
        $version = ['version' => 'unavailable', 'raw' => ''];
        $uptime  = '';
        $channels = [];
        $contacts = [];
        $confs   = [];
        $queues  = [];
        $extIps  = [];
        $configDir = '';
        $serverStats = ['cpu' => null, 'memory' => null, 'disk' => null, 'network' => null];

        try {
            $mgr = asterisk();
            $online = $mgr->isOnline();

            if ($online) {
                $version  = $mgr->version();
                $uptime   = $mgr->uptime()['raw'] ?? '';
                $channels = $tenantId ? $mgr->tenantChannels($tenantId, 30) : [];
                $contacts = $tenantId ? $mgr->tenantContacts($tenantId) : $mgr->contacts();
                $confs    = $this->tenantConferences($mgr->conferences());
                $queues   = $this->tenantLiveRows($mgr->queueStatus(), 'name', 'queues', ['extension']);

                // Contact URIs carry the registered phone's network address;
                // channel Uniqueid values are call identifiers, never IPs.
                if ($tenantId) {
                    try {
                        $tenant = $this->db()->one('SELECT context, domain FROM tenants WHERE id = ?', [$tenantId]) ?? [];
                        $extensions = $this->db()->all(
                            'SELECT extension FROM extensions WHERE tenant_id = ? AND enabled = 1',
                            [$tenantId]
                        );
                        $extIps = self::extensionContactIps(
                            $extensions,
                            $mgr->contactDetails(),
                            (string) ($tenant['domain'] ?? ''),
                            (string) ($tenant['context'] ?? '')
                        );
                    } catch (\Throwable $e) {
                        \App\Core\Logger::info('Status page: contact details unavailable', ['error' => $e->getMessage()]);
                    }
                }
            }
        } catch (\Throwable $e) {
            \App\Core\Logger::info('Status page: Asterisk unavailable', ['error' => $e->getMessage()]);
        }

        if ($isGlobal) {
            try {
                $configDir = (new \App\Services\Asterisk\ConfigGenerator())->dir();
            } catch (\Throwable $e) {
                $configDir = '/etc/asterisk/asterisk_panel';
            }
        }

        // Host CPU / memory / disk / network. Independent of Asterisk, so it
        // is sampled even when AMI is down; every value may be null.
        if ($isGlobal) {
            try {
                $serverStats = (new \App\Services\ServerStats())->sample();
            } catch (\Throwable $e) {
                \App\Core\Logger::info('Status page: server stats unavailable', ['error' => $e->getMessage()]);
            }

        // Feed the 24-hour graph from the page load too, so history grows
        // even when JavaScript is disabled. Capped at one row a minute.
            try {
                $history = new \App\Services\ServerStatsHistory();
                $history->record($serverStats);
                $history->prune();
            } catch (\Throwable $e) {
                \App\Core\Logger::info('Status page: server history unavailable', ['error' => $e->getMessage()]);
            }

        // 24-hour history behind the resource graph. The table is created by
        // scripts/migrate.php; a panel that has not migrated yet just shows
        // the empty state.
            $serverSeries = [];
            try {
                $serverSeries = (new \App\Services\ServerStatsHistory())->series(24, 168);
            } catch (\Throwable $e) {
                \App\Core\Logger::info('Status page: server history unavailable', ['error' => $e->getMessage()]);
            }
        } else {
            $serverSeries = [];
        }

        return $this->view('system/status', [
            'online'     => $online,
            'version'    => $version,
            'uptime'     => $uptime,
            'channels'   => $channels,
            'contacts'   => $contacts,
            'conferences'=> $confs,
            'queues'     => $queues,
            'configDir'  => $configDir,
            'extIps'     => $extIps,
            'serverStats'=> $serverStats,
            'serverSeries'=> $serverSeries,
        ]);
    }

    /** @return array<string,list<string>> extension number => registered IPs */
    public static function extensionContactIps(array $extensions, array $details, string $domain, string $context): array
    {
        $realm = strtolower(rtrim(trim($domain), '.')) ?: $context;
        $safeContext = preg_replace('/[^A-Za-z0-9_]/', '_', $context) ?: '';
        $result = [];
        foreach ($extensions as $extension) {
            $number = (string) ($extension['extension'] ?? '');
            if ($number === '') continue;
            $keys = \App\Services\Asterisk\AsteriskManager::extensionContactKeys($number, $realm, $safeContext);
            foreach (array_unique($keys) as $key) {
                foreach (($details[$key]['ips'] ?? []) as $ip) {
                    if (filter_var($ip, FILTER_VALIDATE_IP) !== false
                        && !in_array($ip, $result[$number] ?? [], true)) {
                        $result[$number][] = $ip;
                    }
                }
            }
        }
        return $result;
    }

    /**
     * GET /system/server-stats — polled by the status page so the resource
     * tiles and the 24-hour graph update without a full page reload.
     */
    public function serverStats(Request $request): Response
    {
        if (!$this->app->auth()->isSuperAdmin()) {
            return $this->json([
                'current' => ['cpu' => null, 'memory' => null, 'disk' => null, 'network' => null],
                'series' => [], 'generated_at' => date('c'),
            ]);
        }
        $stats = ['cpu' => null, 'memory' => null, 'disk' => null, 'network' => null];
        try {
            $stats = (new \App\Services\ServerStats())->sample();
        } catch (\Throwable $e) {
            \App\Core\Logger::info('Server stats: sample unavailable', ['error' => $e->getMessage()]);
        }

        $history = new \App\Services\ServerStatsHistory();
        try {
            // Capped at one row a minute, and anything past 48h is dropped.
            $history->record($stats);
            $history->prune();
        } catch (\Throwable $e) {
            \App\Core\Logger::info('Server stats: history unavailable', ['error' => $e->getMessage()]);
        }

        try {
            $series = $history->series(24, 168);
        } catch (\Throwable $e) {
            $series = [];
        }

        return $this->json([
            'current'      => $stats,
            'series'       => $series,
            'generated_at' => date('c'),
        ]);
    }

    public function update(Request $request): Response
    {
        $status = []; $error = null;
        $service = new UpdateService();
        $updateJob = $service->jobStatus();
        if (in_array($updateJob['state'] ?? '', ['queued', 'running'], true)) {
            $status = [
                'current_version' => $updateJob['current_version'] ?? config('app.version', ''),
                'latest_version' => $updateJob['target_version'] ?? '',
            ];
        } else {
            try { $status = $service->status(); } catch (\Throwable $e) { $error = $e->getMessage(); }
        }
        $current = (string) ($status['current_version'] ?? config('app.version', ''));
        $latest = (string) ($status['latest_version'] ?? '');
        $hasUpdate = $current !== '' && $latest !== '' && $latest !== 'unknown' && version_compare($latest, $current, '>');
        $repo = rtrim((string) config('app.github_repo', ''), '/');
        return $this->view('system/update', [
            'status' => $status, 'error' => $error, 'hasUpdate' => $hasUpdate,
            'repo' => $repo, 'releaseUrl' => $repo . '/releases/latest', 'updateJob' => $updateJob,
        ]);
    }

    public function applyUpdate(Request $request): Response
    {
        try {
            $job = (new UpdateService())->start($this->app->auth()->id());
            $this->audit('system.update.started', 'system', null, ['target' => $job['target_version'] ?? null]);
            if (str_contains(strtolower((string) $request->header('Accept')), 'application/json')) return $this->json($job, 202);
            Flash::info('Update started. Progress will appear on this page.');
        } catch (\Throwable $e) {
            if (str_contains(strtolower((string) $request->header('Accept')), 'application/json')) return $this->json(['error' => $e->getMessage()], 500);
            Flash::error('Update failed: ' . $e->getMessage());
        }
        return Response::redirect('/system/update');
    }

    public function updateProgress(Request $request): Response
    {
        return $this->json((new UpdateService())->jobStatus());
    }

    /** POST /system/apply — regenerate config + reload Asterisk. */
    public function apply(Request $request): Response
    {
        if (!$this->app->auth()->isSuperAdmin()) {
            return Response::text('Forbidden', 403);
        }
        $feature = $request->str('feature', 'all');

        try {
            $results = (new \App\Services\Asterisk\ConfigApplier())->apply($feature);
            $total = array_sum(array_map(static fn (array $r): int => count($r['files']), $results));
            $online = count(array_filter($results, static fn (array $r): bool => $r['online']));
            $restarts = array_filter($results, static fn (array $r): bool => !empty($r['needsRestart']));
            $msg = 'Configuration applied to ' . count($results) . ' Asterisk instance(s) (' . $total . ' files, ' . $online . ' reloaded).';
            if ($restarts !== []) {
                $msg .= ' SIP transports changed for: ' . implode(', ', array_keys($restarts))
                    . ' - transports cannot rebind on reload, so restart those instances (systemctl restart <unit>) to apply the new ports.';
            }
            if ($online < count($results)) {
                $msg .= ' Some AMI connections were unreachable - reload those manually when ready.';
            }

            $this->audit('system.apply', 'system', null, ['feature' => $feature, 'instances' => array_keys($results), 'files' => $total]);
            Flash::success($msg);
        } catch (\Throwable $e) {
            \App\Core\Logger::error('Apply config failed', ['error' => $e->getMessage()]);
            Flash::error('Failed to apply configuration: ' . $e->getMessage());
        }

        return Response::redirect('/system/status');
    }

    /** GET /system/settings */
    public function settings(Request $request): Response
    {
        $tid = $this->tenantId();
        $settings = $this->loadSettings($tid);
        $sipTenant = null;
        $sipTransports = null;
        if ($tid) {
            $tenantRow = $this->db()->one('SELECT id, name, timezone FROM tenants WHERE id = ?', [$tid]);
            $settings['timezone'] = \normalize_timezone(is_string($tenantRow['timezone'] ?? null) ? $tenantRow['timezone'] : null, 'UTC');
            $sipTenant = $tenantRow;
            $sipTransports = \App\Services\Asterisk\SipPort::forTenant($tid);
        }

        return $this->view('system/settings', [
            'settings' => $settings,
            'sipPort'  => \App\Services\Asterisk\SipPort::configured(),
            'sipTransports' => $sipTransports,
            'sipTenant' => $sipTenant,
            'ami'      => [
                'host'     => config('asterisk.ami.host', '127.0.0.1'),
                'port'     => config('asterisk.ami.port', 5038),
                'username' => config('asterisk.ami.username', ''),
                'secret'   => config('asterisk.ami.secret', ''),
            ],
        ]);
    }

    /** POST /system/settings */
    public function saveSettings(Request $request): Response
    {
        $tid = $this->tenantId();
        $panelName = trim($request->str('panel_name'));
        if ($panelName === '' || mb_strlen($panelName) > 80) {
            Flash::error('Panel name is required and must be 80 characters or fewer.');
            return Response::redirect('/system/settings');
        }
        $logoUpload = $this->validateBrandLogo($request->files('panel_logo'));
        if (isset($logoUpload['error'])) {
            Flash::error($logoUpload['error']);
            return Response::redirect('/system/settings');
        }
        $recordingMode = $request->str('recording_mode', 'off');
        if (!in_array($recordingMode, ['off', 'all', 'inbound', 'outbound'], true)) {
            Flash::error('The selected automatic recording mode is invalid.');
            return Response::redirect('/system/settings');
        }
        $recordingStart = $request->str('recording_start', 'full');
        if (!in_array($recordingStart, ['answered', 'full'], true)) {
            Flash::error('The selected recording start mode is invalid.');
            return Response::redirect('/system/settings');
        }
        $timezone = $request->str('timezone', 'UTC');
        if (!\is_valid_timezone($timezone)) {
            Flash::error('The selected timezone is invalid.');
            return Response::redirect('/system/settings');
        }
        if ($tid) {
            $this->db()->update('tenants', $tid, ['timezone' => $timezone, 'updated_at' => date('Y-m-d H:i:s')]);
            if ($this->app->auth()->can('tenant_sip_port.manage')) {
                $ports = [];
                $tcpPort = null;
                $tlsPort = null;
                $udpPort = null;
                foreach (['udp' => 'sip_udp_port', 'tcp' => 'sip_tcp_port', 'tls' => 'sip_tls_port'] as $protocol => $portKey) {
                    $enabled = $request->bool("sip_{$protocol}_enabled", true);
                    $value = trim($request->str("sip_{$protocol}_port"));
                    if ($protocol !== 'udp') {
                        $ports["sip_{$protocol}_enabled"] = $enabled ? '1' : '0';
                    }
                    if ($value !== '' && !\App\Services\Asterisk\SipPort::valid($value)) {
                        Flash::error('SIP ports must be 1024–65535, excluding the RTP range 10000–20000.');
                        return Response::redirect('/system/settings');
                    }
                    // Any port may be assigned to any tenant individually;
                    // only colliding with another tenant is rejected below.
                    if ($value !== '') {
                        $clash = (int) $this->db()->scalar(
                            "SELECT COUNT(*) FROM tenants WHERE id <> ? AND sip_port = ? AND sip_port IS NOT NULL",
                            [$tid, (int) $value]
                        );
                        if ($clash > 0) {
                            Flash::error("Port {$value} is already in use by another tenant. Each tenant needs a unique port.");
                            return Response::redirect('/system/settings');
                        }
                        // 5060 is the shared/default instance's port; a tenant
                        // may claim it only if no other tenant has it.
                        $globalClash = (int) $this->db()->scalar(
                            "SELECT COUNT(*) FROM tenants WHERE id <> ? AND sip_port IS NULL AND enabled = 1",
                            [$tid]
                        );
                        if ((int) $value === \App\Services\Asterisk\SipPort::configured() && $globalClash > 0) {
                            Flash::error("Port {$value} is the default port and is in use by tenants without their own port. Assign them different ports first.");
                            return Response::redirect('/system/settings');
                        }
                    }
                    if ($protocol === 'udp') {
                        // The tenants.sip_port column is the single source of truth.
                        $this->db()->run('DELETE FROM settings WHERE tenant_id = ? AND `key` = ?', [$tid, $portKey]);
                        $udpPort = $value === '' ? null : (int) $value;
                        continue;
                    }
                    if ($protocol === 'tcp') { $tcpPort = $value === '' ? null : (int) $value; }
                    if ($protocol === 'tls') { $tlsPort = $value === '' ? null : (int) $value; }
                    if ($value === '') {
                        // Empty means inherit the global default: remove overrides.
                        $this->db()->run('DELETE FROM settings WHERE tenant_id = ? AND `key` = ?', [$tid, $portKey]);
                        $this->db()->run('DELETE FROM settings WHERE tenant_id = ? AND `key` = ?', [$tid, "sip_{$protocol}_enabled"]);
                        continue;
                    }
                    $ports[$portKey] = $value;
                }
                if ($tcpPort !== null && $tlsPort !== null && $tcpPort === $tlsPort) {
                    Flash::error('SIP TCP and TLS must use different ports.');
                    return Response::redirect('/system/settings');
                }
                // UDP: write the authoritative column. Empty = inherit global.
                $this->db()->run('UPDATE tenants SET sip_port = ?, updated_at = ? WHERE id = ?', [$udpPort, date('Y-m-d H:i:s'), $tid]);
                foreach ($ports as $key => $value) {
                    $existing = $this->db()->one(
                        'SELECT id FROM settings WHERE tenant_id = ? AND `key` = ? ORDER BY id DESC LIMIT 1', [$tid, $key]
                    );
                    if ($existing) {
                        $this->db()->update('settings', (int) $existing['id'], ['value' => (string) $value, 'updated_at' => date('Y-m-d H:i:s')]);
                    } else {
                        $this->db()->insert('settings', ['tenant_id' => $tid, 'key' => $key, 'value' => (string) $value, 'created_at' => date('Y-m-d H:i:s')]);
                    }
                }
            }
        } else {
            $this->saveGlobalSetting('timezone', $timezone);
        }
        date_default_timezone_set($timezone);
        $sipPort = null;
        if ($this->app->auth()->isSuperAdmin()) {
            $sipPort = $request->str('sip_udp_port', (string) SipPort::DEFAULT);
            $tcpPort = $request->str('sip_tcp_port', (string) SipPort::TCP_DEFAULT);
            $tlsPort = $request->str('sip_tls_port', (string) SipPort::TLS_DEFAULT);
            if (!SipPort::valid($sipPort) || !SipPort::valid($tcpPort) || !SipPort::valid($tlsPort)) {
                Flash::error('SIP ports must be 1024–65535, excluding the RTP range 10000–20000.');
                return Response::redirect('/system/settings');
            }
            $tcpEnabled = $request->bool('sip_tcp_enabled', true);
            $tlsEnabled = $request->bool('sip_tls_enabled', true);
            if ($tcpEnabled && $tlsEnabled && $tcpPort === $tlsPort) {
                Flash::error('SIP TCP and TLS must use different TCP ports.');
                return Response::redirect('/system/settings');
            }
            if ((!$tcpEnabled && (int) $this->db()->scalar("SELECT COUNT(*) FROM trunks WHERE transport = 'tcp'") > 0)
                || (!$tlsEnabled && (int) $this->db()->scalar("SELECT COUNT(*) FROM trunks WHERE transport = 'tls'") > 0)) {
                Flash::error('A SIP trunk still uses the transport you are trying to disable. Change that trunk first.');
                return Response::redirect('/system/settings');
            }
            $this->saveGlobalSetting('sip_udp_port', $sipPort);
            $this->saveGlobalSetting('sip_tcp_enabled', $tcpEnabled ? '1' : '0');
            $this->saveGlobalSetting('sip_tcp_port', $tcpPort);
            $this->saveGlobalSetting('sip_tls_enabled', $tlsEnabled ? '1' : '0');
            $this->saveGlobalSetting('sip_tls_port', $tlsPort);
        }

        $keys = ['panel_name', 'company_name', 'company_email', 'company_phone',
                  'voicemail_email_subject', 'voicemail_email_body',
                   'provision_base_url', 'time_format', 'recording_mode', 'recording_start'];

        foreach ($keys as $key) {
            $value = $request->str($key);

            $existing = $this->db()->one(
                'SELECT id FROM settings WHERE `key` = ? AND (tenant_id = ? OR (tenant_id IS NULL AND ? IS NULL)) ORDER BY id DESC LIMIT 1',
                [$key, $tid, $tid]
            );

            if ($existing) {
                $this->db()->update('settings', (int) $existing['id'], [
                    'value'      => $value,
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
            } else {
                $this->db()->run(
                    'INSERT INTO settings (tenant_id, `key`, value, created_at) VALUES (?, ?, ?, ?)',
                    [$tid, $key, $value, date('Y-m-d H:i:s')]
                );
            }
        }

        $oldLogo = (string) ($this->db()->scalar(
            'SELECT value FROM settings WHERE `key` = ? AND (tenant_id = ? OR (tenant_id IS NULL AND ? IS NULL)) ORDER BY id DESC LIMIT 1',
            ['panel_logo', $tid, $tid]
        ) ?? '');
        if ($request->bool('remove_panel_logo')) {
            $this->saveScopedSetting('panel_logo', '', $tid);
            $this->deleteBrandLogo($oldLogo);
        } elseif (isset($logoUpload['tmp_name'], $logoUpload['extension'])) {
            $scope = $tid ? 'tenant-' . $tid : 'global';
            $directory = BASE_PATH . '/storage/branding/' . $scope;
            if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
                Flash::error('The branding storage directory could not be created.');
                return Response::redirect('/system/settings');
            }
            $filename = bin2hex(random_bytes(16)) . '.' . $logoUpload['extension'];
            $destination = $directory . '/' . $filename;
            if (!move_uploaded_file($logoUpload['tmp_name'], $destination)) {
                Flash::error('The panel logo could not be saved.');
                return Response::redirect('/system/settings');
            }
            @chmod($destination, 0640);
            $this->saveScopedSetting('panel_logo', 'branding/' . $scope . '/' . $filename, $tid);
            $this->deleteBrandLogo($oldLogo);
        }

        $this->audit('settings.update', 'settings', $tid);
        $this->applyToAsterisk('settings');
        if ($this->app->auth()->isSuperAdmin()) {
            Flash::success('Settings saved. SIP port configuration was regenerated; restart Asterisk to activate a changed listener port.');
        } else {
            Flash::success('Settings saved.');
        }
        return Response::redirect('/system/settings');
    }

    /** GET /system/audit */
    public function auditLog(Request $request): Response
    {
        $page = $request->page();
        $per  = $request->perPage();

        $tenantId = $this->app->auth()->isSuperAdmin() ? null : $this->tenantId();
        $where = $tenantId ? ' WHERE a.tenant_id = ?' : '';
        $params = $tenantId ? [$tenantId] : [];
        $total = (int) $this->db()->scalar('SELECT COUNT(*) FROM audit_log a' . $where, $params);
        $pages = max(1, (int) ceil($total / $per));
        $page  = min($page, $pages);
        $off   = ($page - 1) * $per;

        $rows = $this->db()->all(
            'SELECT a.*, u.username FROM audit_log a
             LEFT JOIN users u ON u.id = a.user_id
             ' . $where . ' ORDER BY a.id DESC LIMIT ' . (int) $per . ' OFFSET ' . (int) $off,
            $params
        );

        return $this->view('system/audit', [
            'rows' => $rows, 'page' => $page, 'pages' => $pages, 'total' => $total,
        ]);
    }

    /** GET /system/audit-feed — JSON tail for the live view. */
    public function auditFeed(Request $request): Response
    {
        $since = (int) $request->get('since', 0);

        $tenantId = $this->app->auth()->isSuperAdmin() ? null : $this->tenantId();
        $where = $tenantId ? ' AND a.tenant_id = ?' : '';
        $params = $tenantId ? [$since, $tenantId] : [$since];
        $rows = $this->db()->all(
            'SELECT a.*, u.username FROM audit_log a
             LEFT JOIN users u ON u.id = a.user_id
             WHERE a.id > ?' . $where . ' ORDER BY a.id DESC LIMIT 50',
            $params
        );

        return $this->json(['rows' => $rows]);
    }

    private function loadSettings(?int $tid): array
    {
        $rows = $this->db()->all(
            'SELECT `key`, value FROM settings WHERE tenant_id = ? OR tenant_id IS NULL
             ORDER BY CASE WHEN tenant_id IS NULL THEN 0 ELSE 1 END, id',
            [$tid]
        );

        $out = [];
        foreach ($rows as $r) {
            $out[$r['key']] = $r['value'];
        }
        return $out;
    }

    private function saveScopedSetting(string $key, string $value, ?int $tenantId): void
    {
        $existing = $this->db()->one(
            'SELECT id FROM settings WHERE `key` = ? AND (tenant_id = ? OR (tenant_id IS NULL AND ? IS NULL)) ORDER BY id DESC LIMIT 1',
            [$key, $tenantId, $tenantId]
        );
        if ($existing) {
            $this->db()->update('settings', (int) $existing['id'], ['value' => $value, 'updated_at' => date('Y-m-d H:i:s')]);
        } else {
            $this->db()->insert('settings', ['tenant_id' => $tenantId, 'key' => $key, 'value' => $value, 'created_at' => date('Y-m-d H:i:s')]);
        }
    }

    private function validateBrandLogo(?array $file): array
    {
        if (!$file || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return [];
        if ((int) ($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) return ['error' => 'The panel logo upload failed.'];
        if ((int) ($file['size'] ?? 0) < 1 || (int) $file['size'] > 2_097_152) return ['error' => 'Panel logo must be no larger than 2 MB.'];
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file((string) $file['tmp_name']);
        $extensions = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];
        if (!isset($extensions[$mime]) || @getimagesize((string) $file['tmp_name']) === false) {
            return ['error' => 'Panel logo must be a valid PNG, JPEG or WebP image.'];
        }
        return ['tmp_name' => (string) $file['tmp_name'], 'extension' => $extensions[$mime]];
    }

    private function deleteBrandLogo(string $relative): void
    {
        $path = \App\Services\Branding::absoluteLogoPath($relative);
        if ($path) @unlink($path);
    }

    /** Filter global AMI rows to values owned by the selected tenant. */
    private function tenantLiveRows(array $rows, string $rowKey, string $table, array $columns): array
    {
        if ($this->app->auth()->isSuperAdmin()) return $rows;
        $tenantId = $this->tenantId();
        if (!$tenantId) return [];
        $allowed = [];
        foreach ($this->db()->all('SELECT ' . implode(', ', $columns) . " FROM {$table} WHERE tenant_id = ? AND enabled = 1", [$tenantId]) as $item) {
            foreach ($columns as $column) {
                $value = trim((string) ($item[$column] ?? ''));
                if ($value !== '') $allowed[$value] = true;
            }
        }
        return array_values(array_filter($rows, static fn (array $row): bool => isset($allowed[(string) ($row[$rowKey] ?? '')])));
    }

    /** ConfBridge conference IDs are generated as "<pin>@<tenant-context>". */
    private function tenantConferences(array $rows): array
    {
        if ($this->app->auth()->isSuperAdmin()) return $rows;
        $tenantId = $this->tenantId();
        if (!$tenantId) return [];
        $tenant = $this->db()->one('SELECT context FROM tenants WHERE id = ? AND enabled = 1', [$tenantId]);
        if (!$tenant) return [];
        $context = preg_replace('/[^A-Za-z0-9_-]/', '_', (string) $tenant['context']) ?: 'invalid';
        $allowed = [];
        foreach ($this->db()->all('SELECT pin FROM conferences WHERE tenant_id = ? AND enabled = 1', [$tenantId]) as $conference) {
            $pin = preg_replace('/[^A-Za-z0-9*#+_.@-]/', '', (string) $conference['pin']) ?: 'invalid';
            $allowed[$pin . '@' . $context] = true;
        }
        return array_values(array_filter(
            $rows,
            static fn (array $row): bool => isset($allowed[(string) ($row['conference'] ?? '')])
        ));
    }

    private function saveGlobalSetting(string $key, string $value): void
    {
        $existing = $this->db()->one(
            'SELECT id FROM settings WHERE `key` = ? AND tenant_id IS NULL ORDER BY id DESC LIMIT 1',
            [$key]
        );
        $data = ['value' => $value, 'updated_at' => date('Y-m-d H:i:s')];
        if ($existing) {
            $this->db()->update('settings', (int) $existing['id'], $data);
            return;
        }
        $this->db()->run(
            'INSERT INTO settings (tenant_id, `key`, value, created_at) VALUES (NULL, ?, ?, ?)',
            [$key, $value, date('Y-m-d H:i:s')]
        );
    }
}
