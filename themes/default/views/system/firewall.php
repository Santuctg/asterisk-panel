<?php
require dirname(__DIR__) . '/partials/fields.php';
$zoneCidrs = [];
foreach (($zones ?? []) as $z) {
    $zoneCidrs[(int) $z['id']] = array_values(array_filter(explode("\n", (string) $z['cidrs'])));
}
$diff = $diff ?? ['add' => [], 'remove' => []];
$pending = count($diff['add']) + count($diff['remove']);
?>
<div class="page-head">
    <div>
        <h1>Firewall</h1>
        <div class="subtitle">Declarative UFW config - stage changes, preview the diff, apply</div>
    </div>
</div>

<?php if (!empty($error)): ?>
    <div class="card mb-3"><div class="card-body">
        <p class="muted mt-0">UFW helper unavailable: <?= e($error) ?></p>
        <p class="hint">Install it once over SSH: <code class="mono">sudo bash <?= e(BASE_PATH) ?>/scripts/install-firewall-helper.sh www-data</code></p>
    </div></div>
<?php else: ?>

<div class="card mb-3">
    <div class="card-head">
        <h2>Firewall policy</h2>
        <span class="badge <?= $enabled ? 'green' : 'amber' ?>"><span class="dot"></span><?= $enabled ? 'UFW active' : 'UFW inactive' ?></span>
    </div>
    <div class="card-body">
        <form method="post" action="/system/firewall/policy">
            <?= csrf() ?>
            <div class="form-grid">
                <div class="field" style="display:flex;align-items:center;gap:10px;padding-top:22px">
                    <input type="checkbox" id="fwEnabled" name="enabled" value="1" <?= $enabled ? 'checked' : '' ?> style="width:auto">
                    <label for="fwEnabled" style="margin:0">Enable UFW</label>
                </div>
                <div class="field">
                    <label>Default incoming</label>
                    <select name="default_incoming">
                        <option value="deny" <?= $policy['incoming'] === 'deny' ? 'selected' : '' ?>>deny</option>
                        <option value="allow" <?= $policy['incoming'] === 'allow' ? 'selected' : '' ?>>allow</option>
                    </select>
                </div>
                <div class="field">
                    <label>Default outgoing</label>
                    <select name="default_outgoing">
                        <option value="allow" <?= $policy['outgoing'] === 'allow' ? 'selected' : '' ?>>allow</option>
                        <option value="deny" <?= $policy['outgoing'] === 'deny' ? 'selected' : '' ?>>deny</option>
                    </select>
                </div>
            </div>
            <button class="btn btn-primary mt-2">Save policy</button>
        </form>
    </div>
</div>

<div class="card mb-3">
    <div class="card-body" style="display:flex;align-items:center;gap:12px;flex-wrap:wrap">
        <span class="muted">#<?= (int) $revision ?> &middot; <?= $pending > 0 ? '<strong>' . $pending . ' pending change(s)</strong>' : 'in sync' ?></span>
        <span style="flex:1"></span>
        <form method="post" action="/system/firewall/import" style="display:inline"><?= csrf() ?><button class="btn" data-confirm-btn="Replace the config with the current live UFW rules? Staged edits are lost.">Import from live</button></form>
        <a class="btn <?= $pending > 0 ? '' : 'btn-outline' ?>" href="/system/firewall?preview=1">Preview</a>
        <form method="post" action="/system/firewall/validate" style="display:inline"><?= csrf() ?><button class="btn">Validate</button></form>
        <form method="post" action="/system/firewall/apply" style="display:inline"><?= csrf() ?><button class="btn btn-primary" data-confirm-btn="Apply all pending firewall changes now?" <?= $pending === 0 ? 'disabled' : '' ?>>Apply</button></form>
        <form method="post" action="/system/firewall/rollback" style="display:inline"><?= csrf() ?><button class="btn btn-danger" data-confirm-btn="Restore the last applied firewall state?" <?= empty($policy['applied']) && $pending === 0 ? '' : '' ?>>Rollback</button></form>
    </div>
    <?php if ($preview !== null): ?>
    <div class="card-body" style="border-top:1px solid var(--line)">
        <h3 class="mt-0">Preview - what Apply will run</h3>
        <?php if ($pending === 0): ?>
            <p class="hint">Nothing to do - UFW already matches the config.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Change</th><th>Action</th><th>Proto</th><th>Port</th><th>From</th></tr></thead>
                    <tbody>
                    <?php foreach ($diff['remove'] as $r): ?>
                        <tr><td><span class="badge red"><span class="dot"></span>remove</span></td><td><?= e($r['action']) ?></td><td class="mono"><?= e($r['proto']) ?></td><td class="mono"><?= e($r['port']) ?></td><td class="mono"><?= e($r['from'] ?: 'anywhere') ?></td></tr>
                    <?php endforeach; ?>
                    <?php foreach ($diff['add'] as $r): ?>
                        <tr><td><span class="badge green"><span class="dot"></span>add</span></td><td><?= e($r['action']) ?></td><td class="mono"><?= e($r['proto']) ?></td><td class="mono"><?= e($r['port']) ?></td><td class="mono"><?= e($r['from'] ?: 'anywhere') ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        <p class="hint mb-0"><a href="/system/firewall">Close preview</a></p>
    </div>
    <?php endif; ?>
</div>

<div class="card mb-3">
    <div class="card-head"><h2>UFW Rules</h2><span class="badge"><span class="dot"></span><?= count($rules) ?> rules</span></div>
    <div class="card-body">
        <?php $editing = $editing ?? null; ?>
        <form method="post" action="/system/firewall/rules/save" class="mb-3">
            <?= csrf() ?>
            <input type="hidden" name="id" value="<?= (int) ($editing['id'] ?? 0) ?>">
            <div class="form-grid">
                <div class="field">
                    <label>Purpose</label>
                    <input type="text" name="purpose" value="<?= e((string) ($editing['purpose'] ?? '')) ?>" placeholder="e.g. web, ssh, sip" required>
                </div>
                <div class="field">
                    <label>Action</label>
                    <select name="action">
                        <option value="allow" <?= ($editing['action'] ?? '') === 'allow' ? 'selected' : '' ?>>allow</option>
                        <option value="deny" <?= ($editing['action'] ?? '') === 'deny' ? 'selected' : '' ?>>deny</option>
                    </select>
                </div>
                <div class="field">
                    <label>Protocol</label>
                    <select name="proto">
                        <option value="tcp" <?= ($editing['proto'] ?? '') === 'tcp' ? 'selected' : '' ?>>tcp</option>
                        <option value="udp" <?= ($editing['proto'] ?? 'udp') === 'udp' ? 'selected' : '' ?>>udp</option>
                        <option value="both" <?= ($editing['proto'] ?? '') === 'both' ? 'selected' : '' ?>>both</option>
                    </select>
                </div>
                <div class="field">
                    <label>Port</label>
                    <input type="text" name="port" value="<?= e((string) ($editing['port'] ?? '')) ?>" placeholder="80 or 10000:20000" required class="mono">
                </div>
                <div class="field span-2">
                    <label>Sources - one IP or CIDR per line (empty = anywhere)</label>
                    <textarea name="sources" id="fwSources" rows="3" class="mono" placeholder="103.10.0.0/24&#10;41.208.5.12"><?= e((string) ($editing['sources'] ?? '')) ?></textarea>
                    <?php if (($zones ?? []) !== []): ?>
                        <span class="hint">Fill from zone:
                            <select id="fwZoneFill" style="width:auto;display:inline-block">
                                <option value="">- choose zone -</option>
                                <?php foreach ($zones as $z): ?>
                                    <option value="<?= (int) $z['id'] ?>"><?= e($z['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </span>
                    <?php endif; ?>
                </div>
                <div class="field span-2">
                    <label>Comment (optional)</label>
                    <input type="text" name="comment" value="<?= e((string) ($editing['comment'] ?? '')) ?>" placeholder="why this rule exists">
                </div>
            </div>
            <button class="btn btn-primary mt-2"><?= !empty($editing) ? 'Save rule' : 'Add rule' ?></button>
            <?php if (!empty($editing)): ?>
                <a class="btn btn-sm mt-2" href="/system/firewall">Cancel</a>
            <?php endif; ?>
        </form>

        <div class="table-wrap">
            <table>
                <thead><tr><th>Purpose</th><th>Action</th><th>Protocol</th><th>Port</th><th>Source</th><th>Comment</th><th></th></tr></thead>
                <tbody>
                <?php if (($rules ?? []) === []): ?>
                    <tr><td colspan="7" class="muted">No rules in the config yet. Add the ports the panel needs.</td></tr>
                <?php endif; ?>
                <?php foreach ($rules as $rule): $cidrList = array_values(array_filter(preg_split('/\R/', (string) $rule['sources']) ?: [])); ?>
                    <tr>
                        <td><strong><?= e($rule['purpose']) ?></strong></td>
                        <td><span class="badge <?= $rule['action'] === 'allow' ? 'green' : 'red' ?>"><span class="dot"></span><?= e($rule['action']) ?></span></td>
                        <td class="mono"><?= e($rule['proto']) ?></td>
                        <td class="mono"><?= e($rule['port']) ?></td>
                        <td class="mono">
                            <?php if ($cidrList === []): ?><span class="muted">anywhere</span><?php endif; ?>
                            <?php foreach ($cidrList as $c): ?><div><?= e($c) ?></div><?php endforeach; ?>
                        </td>
                        <td><?= e((string) $rule['comment']) ?></td>
                        <td class="ta-r" style="white-space:nowrap">
                            <a class="btn btn-sm" href="/system/firewall?edit=<?= (int) $rule['id'] ?>">Edit</a>
                            <form method="post" action="/system/firewall/rules/delete" style="display:inline">
                                <?= csrf() ?>
                                <input type="hidden" name="id" value="<?= (int) $rule['id'] ?>">
                                <button class="btn btn-sm btn-danger" data-confirm-btn="<?= \App\Controllers\FirewallController::isLowPort((string) $rule['port']) ? 'WARNING: this is an SSH/web rule. Removing it and applying can lock you out of the server. Remove anyway?' : 'Remove this rule from the config?' ?>">Delete</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="hint mt-3 mb-0">Rules are staged: edit freely, then Preview and Apply. Rollback restores the last applied state.</p>
    </div>
</div>

<div class="card mb-3">
    <div class="card-head"><h2>Zones</h2><span class="hint">Named groups of IP addresses</span></div>
    <div class="card-body">
        <?php $editingZone = $editingZone ?? null; ?>
        <form method="post" action="/system/firewall/zones/save" class="mb-3">
            <?= csrf() ?>
            <input type="hidden" name="id" value="<?= (int) ($editingZone['id'] ?? 0) ?>">
            <div class="form-grid">
                <div class="field">
                    <label>Zone name<?= !empty($editingZone) ? ' (editing)' : '' ?></label>
                    <input type="text" name="name" value="<?= e((string) ($editingZone['name'] ?? '')) ?>" placeholder="e.g. Office HQ" required>
                </div>
                <div class="field">
                    <label>Note (optional)</label>
                    <input type="text" name="note" value="<?= e((string) ($editingZone['note'] ?? '')) ?>" placeholder="e.g. Main office internet">
                </div>
            </div>
            <div class="field">
                <label>IP addresses / ranges - one per line</label>
                <textarea name="cidrs" rows="3" placeholder="103.10.0.0/24&#10;41.208.5.12" class="mono"><?= e((string) ($editingZone['cidrs'] ?? '')) ?></textarea>
                <span class="hint">Single IPs or CIDR ranges like 103.10.0.0/24.</span>
            </div>
            <button class="btn btn-primary mt-2"><?= !empty($editingZone) ? 'Save zone' : 'Add zone' ?></button>
            <?php if (!empty($editingZone)): ?>
                <a class="btn btn-sm mt-2" href="/system/firewall">Cancel</a>
            <?php endif; ?>
        </form>

        <?php if (($zones ?? []) === []): ?>
            <p class="hint mb-0">No zones yet. A zone is a saved set of addresses you can apply to any port - e.g. "Office" allowed on the SIP port.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Zone</th><th>Open ports</th><th>Addresses</th><th>Open a port for this zone</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($zones as $zone): $cidrList = array_values(array_filter(explode("\n", (string) $zone['cidrs']))); ?>
                        <tr>
                            <td><strong><?= e($zone['name']) ?></strong><?php if (!empty($zone['note'])): ?><br><span class="hint"><?= e($zone['note']) ?></span><?php endif; ?></td>
                            <td>
                                <?php $zp = $zonePorts[(int) $zone['id']] ?? []; ?>
                                <?php if ($zp === []): ?><span class="hint">none</span><?php endif; ?>
                                <?php foreach ($zp as $r): ?>
                                    <span class="badge <?= $r['action'] === 'ALLOW' ? 'green' : 'red' ?>"><span class="dot"></span><?= e($r['spec'] . ' ' . $r['action']) ?></span>
                                <?php endforeach; ?>
                            </td>
                            <td class="mono"><?= e(implode('<br>', $cidrList)) ?></td>
                            <td>
                                <form method="post" action="/system/firewall/zones/apply" style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">
                                    <?= csrf() ?>
                                    <input type="hidden" name="zone_id" value="<?= (int) $zone['id'] ?>">
                                    <input type="text" name="port" placeholder="port e.g. 5060" size="9" required class="mono">
                                    <select name="proto"><option value="udp">UDP</option><option value="tcp">TCP</option></select>
                                    <select name="action"><option value="allow">Allow</option><option value="deny">Deny</option></select>
                                    <button class="btn btn-sm btn-primary">Apply</button>
                                </form>
                            </td>
                            <td class="ta-r">
                                <a class="btn btn-sm" href="/system/firewall?zoneedit=<?= (int) $zone['id'] ?>">Edit</a>
                                <form method="post" action="/system/firewall/zones/delete" style="display:inline">
                                    <?= csrf() ?>
                                    <input type="hidden" name="id" value="<?= (int) $zone['id'] ?>">
                                    <button class="btn btn-sm btn-danger" data-confirm-btn="Delete this zone? Its firewall rules are removed too.">Delete</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var fill = document.getElementById('fwZoneFill');
    var box = document.getElementById('fwSources');
    if (fill && box) {
        var map = <?= json_encode($zoneCidrs) ?>;
        fill.addEventListener('change', function () {
            var cidrs = map[fill.value] || [];
            box.value = cidrs.join('\n');
        });
    }
});
</script>

<?php endif; ?>
