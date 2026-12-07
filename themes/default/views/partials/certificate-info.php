<?php
/** @var array $ssl */
?>
<?php if (!empty($ssl['certificate_not_before']) || !empty($ssl['certificate_expiry'])): ?>
<div class="form-grid mt-3">
    <div class="field">
        <label>Issuer</label>
        <div><?= e($ssl['certificate_issuer'] ?? '—') ?></div>
    </div>
    <div class="field">
        <label>Valid from</label>
        <div><?= e($ssl['certificate_not_before'] ?? '—') ?></div>
    </div>
    <div class="field">
        <label>Expires</label>
        <div><?= e($ssl['certificate_expiry'] ?? '—') ?></div>
    </div>
    <div class="field">
        <label>Days left</label>
        <?php $days = $ssl['certificate_days_left'] ?? null; ?>
        <div>
            <?= $days === null ? '—' : e((string) $days) ?>
            <?php if (is_int($days) && $days <= 0): ?><span class="badge red"><span class="dot"></span>Expired</span><?php endif; ?>
            <?php if (is_int($days) && $days > 0 && $days <= 14): ?><span class="badge amber"><span class="dot"></span>Renew soon</span><?php endif; ?>
        </div>
    </div>
</div>
<?php endif; ?>
