<?php require dirname(__DIR__) . '/partials/fields.php'; ?>
<div class="page-head">
    <div>
        <h1>Firewall</h1>
        <div class="subtitle">Open the ports the panel and its SIP services need</div>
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
    <div class="card-body">
        <pre class="code-block"><code><?= e(mb_substr((string) $status, 0, 4000)) ?></code></pre>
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
                                <input type="hidden" name="action" value="<?= $isRange ? 'allow-range' : 'allow-port' ?>">
                                <input type="hidden" name="port" value="<?= e($isRange ? $range : $port) ?>">
                                <input type="hidden" name="proto" value="<?= e($proto) ?>">
                                <button class="btn btn-sm btn-primary">Open</button>
                            </form>
                            <form method="post" action="/system/firewall" style="display:inline">
                                <?= csrf() ?>
                                <input type="hidden" name="action" value="<?= $isRange ? 'delete-range' : 'delete-port' ?>">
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
