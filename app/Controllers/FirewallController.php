<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Flash;
use App\Core\Request;
use App\Core\Response;
use App\Services\Ufw;

/**
 * System -> Firewall: declarative UFW management.
 *
 * The firewall_rules table is the source of truth. Saving rules only stages
 * changes; Preview shows the diff, Apply makes UFW match the config, and
 * Rollback restores the last applied state. Superadmin only.
 */
final class FirewallController extends BaseController
{
    public function index(Request $request): Response
    {
        if (!$this->app->auth()->isSuperAdmin()) {
            return Response::text('Forbidden', 403);
        }
        [$status, $error] = Ufw::run('status');
        $db = $this->app->db();
        $rules = $db->all('SELECT * FROM firewall_rules ORDER BY id');
        $live = self::liveEntries(self::parseRules((string) $status));
        $desired = self::desiredEntries($rules);
        $diff = self::diffRules($desired, $live);
        $editId = $request->int('edit', 0);
        return $this->view('system/firewall', [
            'status'  => $status,
            'error'   => $error,
            'enabled' => $error === null && str_contains((string) $status, 'Status: active'),
            'rules'   => $rules,
            'live'    => self::parseRules((string) $status),
            'diff'    => $diff,
            'revision' => (int) $this->setting('fw_revision'),
            'policy'  => [
                'incoming' => $this->setting('fw_default_incoming') ?: 'deny',
                'outgoing' => $this->setting('fw_default_outgoing') ?: 'allow',
            ],
            'preview' => $request->str('preview') === '1' ? $diff : null,
            'editing' => $editId > 0 ? ($db->one('SELECT * FROM firewall_rules WHERE id = ?', [$editId]) ?? null) : null,
        ]);
    }

    /** Save the policy card: UFW on/off + default incoming/outgoing. */
    public function savePolicy(Request $request): Response
    {
        if (!$this->app->auth()->isSuperAdmin()) {
            return Response::text('Forbidden', 403);
        }
        $incoming = $request->str('default_incoming', 'deny');
        $outgoing = $request->str('default_outgoing', 'allow');
        if (!in_array($incoming, ['deny', 'allow'], true) || !in_array($outgoing, ['deny', 'allow'], true)) {
            Flash::error('Invalid policy.');
            return Response::redirect('/system/firewall');
        }
        $db = $this->app->db();
        foreach ([['fw_default_incoming', $incoming], ['fw_default_outgoing', $outgoing]] as [$k, $v]) {
            $id = $db->scalar('SELECT id FROM settings WHERE tenant_id IS NULL AND `key` = ? ORDER BY id DESC LIMIT 1', [$k]);
            $id === null
                ? $db->insert('settings', ['tenant_id' => null, 'key' => $k, 'value' => $v, 'created_at' => date('Y-m-d H:i:s')])
                : $db->update('settings', (int) $id, ['value' => $v]);
        }
        [$status, $error] = Ufw::run('status');
        $isActive = str_contains((string) $status, 'Status: active');
        $wantActive = $request->str('enabled') === '1';
        if ($error === null && $wantActive !== $isActive) {
            [, $err] = Ufw::run($wantActive ? 'enable' : 'disable');
            $error = $err;
        }
        // Push the default policies to UFW when they differ from live.
        $policyError = null;
        if (preg_match('/Default:\s+(\S+)\s+\(incoming\),\s+(\S+)\s+\(outgoing\)/', (string) $status, $m)) {
            if ($m[1] !== $incoming) {
                [, $err] = Ufw::run('default-incoming', [$incoming]);
                $policyError = $err;
            }
            if ($m[2] !== $outgoing) {
                [, $err] = Ufw::run('default-outgoing', [$outgoing]);
                $policyError = $policyError ?? $err;
            }
        }
        $error = $error ?? $policyError;
        $error === null
            ? Flash::success('Firewall policy saved: incoming ' . $incoming . ', outgoing ' . $outgoing . ', UFW ' . ($wantActive ? 'enabled' : 'disabled') . '.')
            : Flash::error('Policy saved but UFW change failed: ' . $error);
        return Response::redirect('/system/firewall');
    }

    /** Stage a rule change in the declarative config (UFW is not touched). */
    public function saveRule(Request $request): Response
    {
        if (!$this->app->auth()->isSuperAdmin()) {
            return Response::text('Forbidden', 403);
        }
        $id = $request->int('id', 0);
        $purpose = trim($request->str('purpose'));
        $action = $request->str('action', 'allow');
        $proto = $request->str('proto', 'udp');
        $port = trim($request->str('port'));
        $sources = implode("\n", $this->cleanCidrs($request->str('sources')));
        $comment = trim($request->str('comment'));
        if (!in_array($action, ['allow', 'deny'], true) || !in_array($proto, ['tcp', 'udp', 'both'], true)) {
            Flash::error('Invalid rule action or protocol.');
            return Response::redirect('/system/firewall' . ($id ? '?edit=' . $id : ''));
        }
        if (!preg_match('/^\d{1,5}(:\d{1,5})?$/', $port)) {
            Flash::error('Port must be a number or a range like 10000:20000.');
            return Response::redirect('/system/firewall' . ($id ? '?edit=' . $id : ''));
        }
        if (str_contains($port, ':')) {
            [$a, $b] = array_map('intval', explode(':', $port));
            if ($a > $b) {
                Flash::error('Range start must not exceed its end.');
                return Response::redirect('/system/firewall' . ($id ? '?edit=' . $id : ''));
            }
        }
        $db = $this->app->db();
        $payload = [
            'purpose' => $purpose !== '' ? $purpose : 'custom',
            'action' => $action, 'proto' => $proto, 'port' => $port,
            'sources' => $sources, 'comment' => $comment !== '' ? $comment : null,
        ];
        if ($id > 0 && $db->one('SELECT id FROM firewall_rules WHERE id = ?', [$id]) !== null) {
            $db->update('firewall_rules', $id, $payload);
            Flash::success('Rule updated (staged). Use Apply to make UFW match.');
        } else {
            $db->insert('firewall_rules', $payload + ['created_at' => date('Y-m-d H:i:s')]);
            Flash::success('Rule added (staged). Use Apply to make UFW match.');
        }
        $this->bumpRevision($db);
        return Response::redirect('/system/firewall');
    }

    /** Remove a rule from the declarative config (staged; Apply executes). */
    public function deleteRule(Request $request): Response
    {
        if (!$this->app->auth()->isSuperAdmin()) {
            return Response::text('Forbidden', 403);
        }
        $id = $request->int('id', 0);
        $rule = $id > 0 ? $this->app->db()->one('SELECT * FROM firewall_rules WHERE id = ?', [$id]) : null;
        if ($rule === null) {
            Flash::error('Rule not found.');
            return Response::redirect('/system/firewall');
        }
        $this->app->db()->delete('firewall_rules', $id);
        $this->bumpRevision($this->app->db());
        $isSip5060 = $rule['purpose'] === 'sip' && (string) $rule['port'] === '5060';
        $warn = self::isLowPort((string) $rule['port']) ? ' (remember: deleting SSH/web rules can lock you out once applied)' : '';
        $warn .= $isSip5060 ? ' (removing SIP 5060/udp rule will break external phone registrations after apply)' : '';
        Flash::success('Rule removed (staged). Use Apply to make UFW match.' . $warn);
        return Response::redirect('/system/firewall');
    }

    /** Make UFW match the declarative config. */
    public function applyChanges(Request $request): Response
    {
        if (!$this->app->auth()->isSuperAdmin()) {
            return Response::text('Forbidden', 403);
        }
        $db = $this->app->db();
        $desired = self::desiredEntries($db->all('SELECT * FROM firewall_rules ORDER BY id'));
        // Block apply if SIP 5060/udp rule is missing - would break external phone registrations
        $hasSip5060 = false;
        foreach ($db->all('SELECT * FROM firewall_rules ORDER BY id') as $r) {
            if ($r['purpose'] === 'sip' && (string) $r['port'] === '5060') {
                $hasSip5060 = true;
                break;
            }
        }
        if (!$hasSip5060) {
            Flash::error('Cannot apply: no SIP 5060/udp rule present - external phone registrations would be broken.');
            return Response::redirect('/system/firewall');
        }
        $live = self::liveEntries(self::parseRules((string) (Ufw::run('status')[0])));
        $diff = self::diffRules($desired, $live);
        $ok = 0;
        $total = count($diff['add']) + count($diff['remove']);
        foreach ($diff['remove'] as $entry) {
            if (self::runEntry('delete', $entry) === null) { $ok++; }
        }
        foreach ($diff['add'] as $entry) {
            if (self::runEntry('add', $entry) === null) { $ok++; }
        }
        if ($total === 0) {
            Flash::success('Firewall is already in sync with the config.');
            return Response::redirect('/system/firewall');
        }
        if ($ok === $total) {
            $this->setSetting($this->app->db(), 'fw_last_applied', json_encode($desired));
            Flash::success('Firewall applied: ' . $total . ' change(s) - UFW now matches the config.');
        } else {
            Flash::error('Applied ' . $ok . ' of ' . $total . ' changes. Check the helper installation.');
        }
        return Response::redirect('/system/firewall');
    }

    /** Restore the last applied state (undo staged-and-applied drift). */
    public function rollback(Request $request): Response
    {
        if (!$this->app->auth()->isSuperAdmin()) {
            return Response::text('Forbidden', 403);
        }
        $snapshot = $this->setting('fw_last_applied');
        if ($snapshot === '' || $snapshot === null) {
            Flash::error('Nothing to roll back - no changes have been applied yet.');
            return Response::redirect('/system/firewall');
        }
        $desired = json_decode((string) $snapshot, true);
        if (!is_array($desired)) {
            Flash::error('The last applied state is unreadable.');
            return Response::redirect('/system/firewall');
        }
        $live = self::liveEntries(self::parseRules((string) (Ufw::run('status')[0])));
        $diff = self::diffRules($desired, $live);
        $ok = 0;
        $total = count($diff['add']) + count($diff['remove']);
        foreach ($diff['remove'] as $entry) {
            if (self::runEntry('delete', $entry) === null) { $ok++; }
        }
        foreach ($diff['add'] as $entry) {
            if (self::runEntry('add', $entry) === null) { $ok++; }
        }
        $total === 0
            ? Flash::success('Nothing to roll back - UFW already matches the last applied state.')
            : ($ok === $total
                ? Flash::success('Rolled back: UFW restored to the last applied state (' . $total . ' change(s)).')
                : Flash::error('Rolled back ' . $ok . ' of ' . $total . ' changes.'));
        return Response::redirect('/system/firewall');
    }

    /** Check the declarative config for problems; flash the result. */
    public function validate(Request $request): Response
    {
        if (!$this->app->auth()->isSuperAdmin()) {
            return Response::text('Forbidden', 403);
        }
        $rules = $this->app->db()->all('SELECT * FROM firewall_rules ORDER BY id');
        $problems = [];
        $hasSsh = false;
        foreach ($rules as $rule) {
            $label = $rule['purpose'] . ' ' . $rule['port'];
            if (!preg_match('/^\d{1,5}(:\d{1,5})?$/', (string) $rule['port'])) {
                $problems[] = $label . ': invalid port';
            } elseif (str_contains((string) $rule['port'], ':')) {
                [$a, $b] = array_map('intval', explode(':', (string) $rule['port']));
                if ($a > $b) { $problems[] = $label . ': range start after end'; }
            }
            foreach (preg_split('/\R/', (string) $rule['sources']) ?: [] as $cidr) {
                if ($cidr !== '' && Ufw::validCidr($cidr) === '') {
                    $problems[] = $label . ': invalid source ' . $cidr;
                }
            }
            if ($rule['action'] === 'allow' && in_array($rule['proto'], ['tcp', 'both'], true)
                && in_array((string) $rule['port'], ['22', '2222'], true)) {
                $hasSsh = true;
            }
        }
        if (!$hasSsh) {
            $problems[] = 'no rule allows SSH (22 or 2222/tcp) - applying could lock you out';
        }
        $hasSip = false;
        foreach ($rules as $rule) {
            if ($rule['purpose'] === 'sip' && (string) $rule['port'] === '5060') {
                $hasSip = true;
                break;
            }
        }
        if (!$hasSip) {
            $problems[] = 'no rule allows SIP 5060/udp - applying could break external phone registrations';
        }
        $problems === []
            ? Flash::success('Config is valid: ' . count($rules) . ' rules checked, SSH access preserved.')
            : Flash::error('Config problems: ' . implode('; ', $problems));
        return Response::redirect('/system/firewall');
    }

    /** Replace the config with the current live UFW rules (grouped per port). */
    public function importLive(Request $request): Response
    {
        if (!$this->app->auth()->isSuperAdmin()) {
            return Response::text('Forbidden', 403);
        }
        [$status, $error] = Ufw::run('status');
        if ($error !== null) {
            Flash::error('Cannot read UFW: ' . $error);
            return Response::redirect('/system/firewall');
        }
        $live = self::liveEntries(self::parseRules((string) $status));
        $groups = self::groupLiveEntries($live);
        ksort($groups);
        $db = $this->app->db();
        $db->exec('DELETE FROM firewall_rules');
        $imported = [];
        foreach ($groups as $g) {
            $protos = array_keys($g['protos']);
            $proto = count($protos) === 2 ? 'both' : ($protos[0] ?? 'udp');
            $sources = array_keys($g['sources']);
            $row = [
                'purpose' => self::guessPurpose($g['port']),
                'action' => $g['action'], 'proto' => $proto, 'port' => $g['port'],
                'sources' => implode("\n", $sources),
                'comment' => 'imported from live UFW',
                'created_at' => date('Y-m-d H:i:s'),
            ];
            $db->insert('firewall_rules', $row);
            $imported = array_merge($imported, self::desiredEntries([$row]));
        }
        $this->setSetting($db, 'fw_last_applied', json_encode($imported));
        $this->bumpRevision($db);
        Flash::success('Imported ' . count($groups) . ' rule(s) from live UFW into the config.');
        return Response::redirect('/system/firewall');
    }

    /** Group live entries by action+port: merge protocols and sources per row. */
    public static function groupLiveEntries(array $live): array
    {
        $groups = [];
        foreach ($live as $e) {
            $key = $e['action'] . '|' . $e['port'];
            if (!isset($groups[$key])) {
                $groups[$key] = ['action' => $e['action'], 'port' => $e['port'], 'protos' => [], 'sources' => []];
            }
            $groups[$key]['protos'][$e['proto']] = true;
            if ($e['from'] !== '') { $groups[$key]['sources'][$e['from']] = true; }
        }
        ksort($groups);
        return $groups;
    }

    /** Guess a purpose label for an imported port. */
    private static function guessPurpose(string $port): string
    {
        return match (true) {
            in_array($port, ['22', '2222'], true) => 'ssh',
            in_array($port, ['80', '443'], true) => 'web',
            $port === (string) \App\Services\SipProxyManager::LISTEN_PORT() => 'sip',
            str_contains($port, ':')
                && (int) explode(':', $port)[0] === (int) \App\Core\Config::get('asterisk.rtp_start', 10000) => 'rtp',
            default => 'custom',
        };
    }

    /** Config entries from declarative rows ("both" expands to udp + tcp). */
    public static function desiredEntries(array $rules): array
    {
        $entries = [];
        foreach ($rules as $rule) {
            $protos = $rule['proto'] === 'both' ? ['udp', 'tcp'] : [$rule['proto']];
            $sources = array_values(array_filter(preg_split('/\R/', (string) ($rule['sources'] ?? '')) ?: []));
            foreach ($protos as $proto) {
                if ($sources === []) {
                    $entries[] = ['action' => $rule['action'], 'proto' => $proto, 'port' => (string) $rule['port'], 'from' => ''];
                    continue;
                }
                foreach ($sources as $from) {
                    $entries[] = ['action' => $rule['action'], 'proto' => $proto, 'port' => (string) $rule['port'], 'from' => $from];
                }
            }
        }
        return $entries;
    }

    /** Config entries from parsed `ufw status` rows. */
    public static function liveEntries(array $rules): array
    {
        $entries = [];
        foreach ($rules as $rule) {
            [$port, $proto] = array_pad(explode('/', $rule['spec']), 2, 'udp');
            $entries[] = [
                'action' => $rule['action'] === 'ALLOW' ? 'allow' : 'deny',
                'proto' => $proto, 'port' => $port,
                'from' => $rule['from'] === 'Anywhere' ? '' : $rule['from'],
            ];
        }
        return $entries;
    }

    /** What Apply must do: rules to add and rules to remove. */
    public static function diffRules(array $desired, array $live): array
    {
        $key = static fn (array $e): string => $e['action'] . '|' . $e['proto'] . '|' . $e['port'] . '|' . $e['from'];
        $want = [];
        foreach ($desired as $e) { $want[$key($e)] = $e; }
        $have = [];
        foreach ($live as $e) { $have[$key($e)] = $e; }
        $add = array_values(array_diff_key($want, $have));
        $remove = array_values(array_diff_key($have, $want));
        return ['add' => $add, 'remove' => $remove];
    }

    /** Run one entry through the helper; null on success. */
    private static function runEntry(string $mode, array $entry): ?string
    {
        $action = $entry['action'];
        $prefix = $mode === 'delete' ? 'delete-' : '';
        $isRange = str_contains($entry['port'], ':');
        if ($entry['from'] !== '') {
            [, $error] = Ufw::run($prefix . $action . '-from', [$entry['from'], $entry['port'], $entry['proto']]);
        } else {
            [, $error] = Ufw::run($prefix . $action . ($isRange ? '-range' : '-port'), [$entry['port'], $entry['proto']]);
        }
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

    private function cleanCidrs(string $raw): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $part) {
            if ($part === '') { continue; }
            $cidr = Ufw::validCidr($part);
            if ($cidr !== '' && !in_array($cidr, $out, true)) {
                $out[] = $cidr;
            }
        }
        return $out;
    }

    private function setting(string $key): ?string
    {
        try {
            $v = $this->app->db()->scalar(
                'SELECT value FROM settings WHERE tenant_id IS NULL AND `key` = ? ORDER BY id DESC LIMIT 1',
                [$key]
            );
        } catch (\Throwable) {
            return null;
        }
        return $v === null ? null : (string) $v;
    }

    /** Insert or update a global setting row. */
    private function setSetting(\App\Core\Database $db, string $key, string $value): void
    {
        $id = $db->scalar('SELECT id FROM settings WHERE tenant_id IS NULL AND `key` = ? ORDER BY id DESC LIMIT 1', [$key]);
        $id === null
            ? $db->insert('settings', ['tenant_id' => null, 'key' => $key, 'value' => $value, 'created_at' => date('Y-m-d H:i:s')])
            : $db->update('settings', (int) $id, ['value' => $value]);
    }

    private function bumpRevision(\App\Core\Database $db): void
    {
        $next = (int) ($this->setting('fw_revision') ?? 0) + 1;
        $this->setSetting($db, 'fw_revision', (string) $next);
    }
}
