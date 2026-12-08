<?php require dirname(__DIR__) . '/partials/fields.php'; ?>
<div class="page-head">
    <div>
        <h1>Firewall</h1>
        <div class="subtitle">Open and block ports for the panel and its SIP services</div>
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
        <h2>Firewall status</h2>
        <span class="badge <?= $enabled ? 'green' : 'amber' ?>"><span class="dot"></span><?= $enabled ? 'UFW active' : 'UFW inactive' ?></span>
        <form method="post" action="/system/firewall/power" style="display:inline;margin-left:auto">
            <?= csrf() ?>
            <input type="hidden" name="state" value="<?= $enabled ? 'off' : 'on' ?>">
            <button class="btn btn-sm <?= $enabled ? 'btn-danger' : 'btn-primary' ?>" data-confirm-btn="<?= $enabled ? 'Disable the firewall? All ports become reachable.' : 'Enable the firewall? SSH (22/2222) and web (80/443) are allowed automatically first.' ?>"><?= $enabled ? 'Disable UFW' : 'Enable UFW' ?></button>
        </form>
    </div>
</div>

<div class="card mb-3">
    <div class="card-head"><h2>Live rules</h2><span class="badge"><span class="dot"></span><?= count($rules) ?> rules</span></div>
    <div class="card-body">
        <div class="table-wrap">
            <table>
                <thead><tr><th>Port / Range</th><th>Action</th><th>From</th><th></th></tr></thead>
                <tbody>
                <?php if ($rules === []): ?>
                    <tr><td colspan="4" class="muted">No rules yet. Use Open all required ports below.</td></tr>
                <?php endif; ?>
                <?php foreach ($rules as $rule): ?>
                    <tr>
                        <td class="mono"><?= e($rule['spec']) ?></td>
                        <td><span class="badge <?= $rule['action'] === 'ALLOW' ? 'green' : 'red' ?>"><span class="dot"></span><?= e($rule['action']) ?></span></td>
                        <td class="mono"><?= $rule['from'] === 'Anywhere' ? '<span class="muted">anywhere</span>' : e($rule['from']) ?></td>
                        <td class="ta-r">
                            <form method="post" action="/system/firewall" style="display:inline">
                                <?= csrf() ?>
                                <input type="hidden" name="action" value="<?= $rule['action'] === 'ALLOW' ? 'delete-allow' : 'delete-deny' ?>">
                                <input type="hidden" name="port" value="<?= e(explode('/', $rule['spec'])[0]) ?>">
                                <input type="hidden" name="proto" value="<?= e(explode('/', $rule['spec'])[1] ?? 'udp') ?>">
                                <input type="hidden" name="from" value="<?= e($rule['from']) ?>">
                                <button class="btn btn-sm btn-danger" data-confirm-btn="<?= \App\Controllers\FirewallController::isLowPort($rule['spec']) ? 'WARNING: this is an SSH/web management port. Deleting it while the firewall is active can lock you out of the server. Delete anyway?' : 'Delete this rule?' ?>">Delete</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<div class="card mb-3">
    <div class="card-head"><h2>Zones</h2><span class="hint">Named groups of IP addresses - open or block ports only for those addresses</span></div>
    <div class="card-body">
        <?php $editing = $editing ?? null; ?>
        <form method="post" action="/system/firewall/zones/save" class="mb-3">
            <?= csrf() ?>
            <input type="hidden" name="id" value="<?= (int) ($editing['id'] ?? 0) ?>">
            <div class="form-grid">
                <div class="field">
                    <label>Zone name<?= !empty($editing) ? ' (editing)' : '' ?></label>
                    <input type="text" name="name" value="<?= e((string) ($editing['name'] ?? '')) ?>" placeholder="e.g. Office HQ" required>
                </div>
                <div class="field">
                    <label>Note (optional)</label>
                    <input type="text" name="note" value="<?= e((string) ($editing['note'] ?? '')) ?>" placeholder="e.g. Main office internet">
                </div>
            </div>
            <div class="field">
                <label>IP addresses / ranges - one per line</label>
                <textarea name="cidrs" rows="3" placeholder="103.10.0.0/24&#10;41.208.5.12" class="mono"><?= e(str_replace("\n", "\n", (string) ($editing['cidrs'] ?? ''))) ?></textarea>
                <span class="hint">Single IPs or CIDR ranges like 103.10.0.0/24.</span>
            </div>
            <button class="btn btn-primary mt-2"><?= !empty($editing) ? 'Save zone' : 'Add zone' ?></button>
            <?php if (!empty($editing)): ?>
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
                                <a class="btn btn-sm" href="/system/firewall?edit=<?= (int) $zone['id'] ?>">Edit</a>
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

<div class="card mb-3">
    <div class="card-head"><h2>Add a custom rule</h2></div>
    <div class="card-body">
        <form method="post" action="/system/firewall/add" class="form-inline">
            <?= csrf() ?>
            <div class="form-grid">
                <?php echo field_text('rule_port', 'Port or range', '', [
                    'placeholder' => 'e.g. 5072 or 16384:16392',
                    'required' => true,
                    'hint' => 'A single port or a range like 16384:16392. Ports below 1024 are protected.',
                ]); ?>
                <div class="field">
                    <label>Protocol</label>
                    <select name="rule_proto">
                        <option value="udp">UDP</option>
                        <option value="tcp">TCP</option>
                    </select>
                </div>
                <div class="field">
                    <label>Action</label>
                    <select name="rule_action">
                        <option value="allow">Allow (open)</option>
                        <option value="deny">Deny (block)</option>
                    </select>
                    <span class="hint">Deny blocks the port even if another rule allows it.</span>
                </div>
            </div>
            <button class="btn btn-primary mt-3">Add rule</button>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-head"><h2>Required ports</h2></div>
    <div class="card-body">
        <div class="table-wrap">
            <table>
                <thead><tr><th>Port</th><th>Protocol</th><th>Purpose</th><th>Action</th></tr></thead>
                <tbody>
                <?php $purposes = ['SIP phone port (all tenants)', 'SIP TCP', 'SIP TLS', 'RTP media range']; $i = 0; ?>
                <?php foreach ($requiredPorts as $spec): $isRange = is_string($spec); ?>
                    <?php
                    if ($isRange) { [$range, $proto] = explode('|', $spec); $display = $range; }
                    else { [$port, $proto] = $spec; $display = (string) $port; }
                    $purpose = $purposes[$i] ?? 'Panel port'; $i++;
                    ?>
                    <tr>
                        <td class="mono"><?= e($display) ?></td>
                        <td class="mono"><?= e($proto) ?></td>
                        <td><?= e($purpose) ?></td>
                        <td>
                            <form method="post" action="/system/firewall" style="display:inline">
                                <?= csrf() ?>
                                <input type="hidden" name="action" value="allow">
                                <input type="hidden" name="port" value="<?= e($isRange ? $range : $port) ?>">
                                <input type="hidden" name="proto" value="<?= e($proto) ?>">
                                <button class="btn btn-sm btn-primary">Open</button>
                            </form>
                            <form method="post" action="/system/firewall" style="display:inline">
                                <?= csrf() ?>
                                <input type="hidden" name="action" value="delete-allow">
                                <input type="hidden" name="port" value="<?= e($isRange ? $range : $port) ?>">
                                <input type="hidden" name="proto" value="<?= e($proto) ?>">
                                <button class="btn btn-sm btn-danger" data-confirm-btn="Close this port? Phones or calls may stop working.">Close</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="hint mt-3 mb-0">Open ports before pointing phones at them. Internal Asterisk listeners (5070+) must stay blocked from the internet - only the SIP proxy port above should be public.</p>
    </div>
    <div class="card-foot">
        <form method="post" action="/system/firewall/all">
            <?= csrf() ?>
            <button class="btn btn-primary">Open all required ports</button>
        </form>
    </div>
</div>
<?php endif; ?>
