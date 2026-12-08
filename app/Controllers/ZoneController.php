<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Flash;
use App\Core\Request;
use App\Core\Response;
use App\Services\Ufw;

/** System -> Firewall zones: named groups of CIDRs applied to ports. Superadmin only. */
final class ZoneController extends BaseController
{
    /** Create or update a zone (id 0/empty = create). */
    public function save(Request $request): Response
    {
        if (!$this->app->auth()->isSuperAdmin()) {
            return Response::text('Forbidden', 403);
        }
        $id = $request->int('id', 0);
        $name = trim($request->str('name'));
        $note = trim($request->str('note'));
        $cidrs = $this->cleanCidrs($request->str('cidrs'));
        if ($name === '' || !preg_match('/^[\w .-]{1,80}$/', $name)) {
            Flash::error('Zone name is required (letters, digits, spaces, . - _).');
            return Response::redirect('/system/firewall' . ($id ? '?edit=' . $id : ''));
        }
        if ($cidrs === []) {
            Flash::error('Add at least one IP or CIDR (one per line), e.g. 103.10.0.0/24.');
            return Response::redirect('/system/firewall' . ($id ? '?edit=' . $id : ''));
        }
        $db = $this->app->db();
        $dup = $db->one('SELECT id FROM firewall_zones WHERE name = ? AND id != ?', [$name, $id]);
        if ($dup !== null) {
            Flash::error('A zone with that name already exists.');
            return Response::redirect('/system/firewall' . ($id ? '?edit=' . $id : ''));
        }
        $payload = [
            'name' => $name,
            'cidrs' => implode("\n", $cidrs),
            'note' => $note !== '' ? $note : null,
        ];
        if ($id > 0 && $db->one('SELECT id FROM firewall_zones WHERE id = ?', [$id]) !== null) {
            $db->update('firewall_zones', $id, $payload);
            Flash::success('Zone updated: ' . $name);
        } else {
            $db->insert('firewall_zones', $payload + ['created_at' => date('Y-m-d H:i:s')]);
            Flash::success('Zone created: ' . $name);
        }
        return Response::redirect('/system/firewall');
    }

    /** Delete a zone and remove its ufw rules. */
    public function delete(Request $request): Response
    {
        if (!$this->app->auth()->isSuperAdmin()) {
            return Response::text('Forbidden', 403);
        }
        $id = $request->int('id', 0);
        $db = $this->app->db();
        $zone = $id > 0 ? $db->one('SELECT * FROM firewall_zones WHERE id = ?', [$id]) : null;
        if ($zone === null) {
            Flash::error('Zone not found.');
            return Response::redirect('/system/firewall');
        }
        // Clean up every ufw rule scoped to this zone's CIDRs.
        [$status,] = Ufw::run('status');
        $cidrs = $this->cleanCidrs((string) ($zone['cidrs'] ?? ''));
        $removed = 0;
        foreach (FirewallController::parseRules((string) $status) as $rule) {
            if (in_array($rule['from'], $cidrs, true)) {
                $spec = explode('/', $rule['spec']);
                $port = $spec[0];
                $proto = $spec[1] ?? 'udp';
                $verb = ($rule['action'] === 'ALLOW' ? 'delete-allow' : 'delete-deny') . '-from';
                [, $err] = Ufw::run($verb, [$rule['from'], $port, $proto]);
                if ($err === null) { $removed++; }
            }
        }
        $db->delete('firewall_zones', (int) $zone['id']);
        Flash::success('Zone deleted: ' . $zone['name'] . ($removed > 0 ? ' (' . $removed . ' firewall rules removed)' : ''));
        return Response::redirect('/system/firewall');
    }

    /** Apply a zone to a port: one ufw rule per CIDR in the zone. */
    public function applyZone(Request $request): Response
    {
        if (!$this->app->auth()->isSuperAdmin()) {
            return Response::text('Forbidden', 403);
        }
        $id = $request->int('zone_id', 0);
        $spec = $request->str('port');
        $proto = $request->str('proto', 'udp');
        $action = $request->str('action', 'allow');
        $db = $this->app->db();
        $zone = $id > 0 ? $db->one('SELECT * FROM firewall_zones WHERE id = ?', [$id]) : null;
        if ($zone === null || !in_array($action, ['allow', 'deny'], true)
            || !preg_match('/^\d{1,5}(:\d{1,5})?$/', $spec)
            || !in_array($proto, ['udp', 'tcp'], true)) {
            Flash::error('Invalid zone rule request.');
            return Response::redirect('/system/firewall');
        }
        $cidrs = $this->cleanCidrs((string) $zone['cidrs']);
        $ok = 0;
        foreach ($cidrs as $cidr) {
            [, $err] = Ufw::run($action . '-from', [$cidr, $spec, $proto]);
            if ($err === null) { $ok++; }
        }
        if ($ok === count($cidrs)) {
            Flash::success('Zone "' . $zone['name'] . '" applied: ' . $action . ' ' . $spec . '/' . $proto . ' for ' . count($cidrs) . ' address(es).');
        } else {
            Flash::error('Zone "' . $zone['name'] . '": only ' . $ok . ' of ' . count($cidrs) . ' rules applied. Check the helper installation.');
        }
        return Response::redirect('/system/firewall');
    }

    /** Split a textarea of addresses into validated CIDRs (invalid entries dropped). */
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
}
