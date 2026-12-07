<?php require dirname(__DIR__) . '/partials/fields.php'; ?>
<div class="page-head">
    <div>
        <h1>Backup &amp; Restore</h1>
        <div class="subtitle">Save or restore the panel database, storage and Asterisk configuration</div>
    </div>
</div>

<div class="card mb-3">
    <div class="card-head"><h2>Create a backup</h2></div>
    <form method="post" action="/system/backup">
        <?= csrf() ?>
        <div class="card-body">
            <p class="muted mt-0">Archives are written to <code class="mono"><?= e($backupDir) ?></code>. Database driver: <strong><?= e($dbDriver) ?></strong>.</p>
            <label class="check"><input type="checkbox" name="include_asterisk" value="1" checked><span>Include generated Asterisk configuration</span></label>
            <label class="check"><input type="checkbox" name="include_recordings" value="1" <?= empty($isRoot) ? 'disabled' : '' ?>><span>Include call recordings<?= empty($isRoot) ? ' (only the CLI backup can read them - run it as root)' : '' ?></span></label>
        </div>
        <div class="card-foot"><button class="btn btn-primary">Create backup</button></div>
    </form>
</div>

<div class="card mb-3">
    <div class="card-head"><h2>Upload an archive</h2></div>
    <form method="post" action="/system/backup/upload" enctype="multipart/form-data">
        <?= csrf() ?>
        <div class="card-body">
            <input type="file" name="archive" accept=".gz,.tgz,application/gzip" required>
            <p class="hint mb-0">Upload first, then restore it from the list below. The archive version must match the installed panel version.</p>
        </div>
        <div class="card-foot"><button class="btn">Upload</button></div>
    </form>
</div>

<div class="card">
    <div class="card-head"><h2>Available backups</h2></div>
    <?php if (!$backups): ?>
        <div class="card-body"><p class="muted mt-0">No backups yet.</p></div>
    <?php else: ?>
    <div class="table-wrap">
        <table>
            <thead><tr><th>File</th><th>Created</th><th>Version</th><th>Size</th><th>Contents</th><th>Actions</th></tr></thead>
            <tbody>
            <?php foreach ($backups as $backup): $includes = $backup['includes']; ?>
                <tr>
                    <td class="mono"><?= e($backup['name']) ?><?= $backup['valid'] ? '' : ' <span class="badge red"><span class="dot"></span>invalid</span>' ?></td>
                    <td><?= e($backup['created_at']) ?></td>
                    <td><?= e($backup['version'] ?: '—') ?></td>
                    <td><?= e(number_format($backup['size'] / 1024, 1)) ?> KB</td>
                    <td>
                        <?php if (!empty($includes['database'])): ?><span class="permission-chip">database</span><?php endif; ?>
                        <?php foreach (($includes['storage'] ?? []) as $entry): ?><span class="permission-chip">storage/<?= e($entry) ?></span><?php endforeach; ?>
                        <?php if (!empty($includes['asterisk'])): ?><span class="permission-chip">asterisk</span><?php endif; ?>
                        <?php if (!empty($includes['recordings'])): ?><span class="permission-chip">recordings</span><?php endif; ?>
                    </td>
                    <td class="role-actions">
                        <a class="btn btn-sm" href="/system/backup/download?file=<?= urlencode($backup['name']) ?>">Download</a>
                        <details>
                            <summary class="btn btn-sm">Restore</summary>
                            <form method="post" action="/system/backup/restore" class="role-editor">
                                <?= csrf() ?>
                                <input type="hidden" name="file" value="<?= e($backup['name']) ?>">
                                <p class="hint">This replaces the database, storage and Asterisk configuration. A safety backup is created first. Type the file name to confirm:</p>
                                <input type="text" name="confirm" placeholder="<?= e($backup['name']) ?>" required>
                                <button class="btn btn-primary" data-confirm-btn="Restore this backup and replace the current data?">Restore now</button>
                            </form>
                        </details>
                        <form method="post" action="/system/backup/delete">
                            <?= csrf() ?>
                            <input type="hidden" name="file" value="<?= e($backup['name']) ?>">
                            <button class="btn btn-sm btn-danger" data-confirm-btn="Delete this backup?">Delete</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div>
