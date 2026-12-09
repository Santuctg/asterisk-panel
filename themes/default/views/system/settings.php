<?php
/**
 * System settings. Expects: $settings (key=>value), $ami
 */
require dirname(__DIR__) . '/partials/fields.php';

$s = static fn (string $k, string $d = '') => $settings[$k] ?? $d;
?>

<div class="page-head">
    <div>
        <h1>Settings</h1>
        <div class="subtitle">Tenant details, SIP transports, branding and defaults</div>
    </div>
    <div class="page-actions">
        <a href="/system/status" class="btn"><?= $this->fragment('icons/pulse') ?> Status</a>
    </div>
</div>

<form method="post" action="/system/settings" enctype="multipart/form-data">
    <?= csrf() ?>

<?php if (!empty($sipTransports)): ?>
<div class="card" id="sip-transports">
    <div class="card-head"><h2>SIP transports</h2></div>
    <div class="card-body">
        <div class="form-grid">
            <?php echo field_text('sip_udp_port', 'SIP UDP port (phones)', (string) \App\Services\Asterisk\SipPort::configured(), [
                'type' => 'number', 'min' => 1024, 'max' => 65535,
                'hint' => 'Every phone from every tenant registers on this port. Extensions are isolated by dialplan context, not by port.',
            ]); ?>
            <?php
            $sipFields = [
                ['sip_tcp_enabled', 'SIP TCP', 'tcp_enabled', 'Turn Off to stop TCP registrations.'],
                ['sip_tcp_port', 'SIP TCP port', 'tcp_port', ''],
                ['sip_tls_enabled', 'SIP TLS', 'tls_enabled', 'Turn Off to stop encrypted SIP signalling.'],
                ['sip_tls_port', 'SIP TLS port', 'tls_port', 'TLS must use a different TCP port.'],
            ];
            foreach ($sipFields as [$name, $label, $key, $hint]):
                $value = $sipTransports[$key];
                if ($key === 'tcp_enabled' || $key === 'tls_enabled') {
                    echo field_select($name, $label, ['1' => 'On', '0' => 'Off'], $value ? '1' : '0', [
        'attrs' => 'data-transport-toggle="' . ($key === 'tcp_enabled' ? 'sip_tcp_port' : 'sip_tls_port') . '"',
                        'hint' => $hint,
                    ]);
                } else {
                    echo field_text($name, $label, (string) $value, [
                        'type' => 'number', 'min' => 1024, 'max' => 65535,
                        'hint' => $hint,
                    ]);
                }
            endforeach;
            ?>
        </div>
        <p class="hint mt-3 mb-0">One global setting for every tenant on a single Asterisk instance; each tenant keeps its own dialplan context. Changing the UDP phone port or transports requires Apply config + Asterisk restart to rebind.</p>
    </div>
</div>
<?php endif; ?>

    <div class="card" id="panel-branding">
        <div class="card-head"><h2>Panel branding</h2></div>
        <div class="card-body">
            <div class="form-grid">
                <?php echo field_text('panel_name', 'Panel name', $s('panel_name', config('app.name', 'Asterisk Panel')), [
                    'required' => true, 'span' => true,
                    'hint' => 'Used in the main panel, sign-in screen and Web Phone.',
                ]); ?>
                <div class="field span-2">
                    <label for="panel_logo">Panel logo</label>
                    <?php if (!empty($branding['logo_url'])): ?><img class="branding-logo-preview" src="<?= e($branding['logo_url']) ?>" alt="Current panel logo"><?php endif; ?>
                    <input id="panel_logo" name="panel_logo" type="file" accept="image/png,image/jpeg,image/webp">
                    <span class="hint">PNG, JPEG or WebP; maximum 2 MB. A square or horizontal transparent image works best.</span>
                </div>
                <?php if (!empty($branding['logo_url'])): ?><div class="span-2"><?= field_check('remove_panel_logo', 'Remove current logo', false, 'Return to the generated panel initial.') ?></div><?php endif; ?>
            </div>
        </div>
    </div>

    <div class="card" id="business-details">
        <div class="card-head"><h2>Business details</h2></div>
        <div class="card-body">
            <div class="form-grid">
                <?php echo field_text('company_name', 'Company name', $s('company_name'), ['span' => true]); ?>
                <?php echo field_text('company_email', 'Email address', $s('company_email'), ['type' => 'email']); ?>
                <?php echo field_text('company_phone', 'Phone number', $s('company_phone'), ['type' => 'tel']); ?>
                <?php echo field_select('timezone', 'Timezone', timezone_options(), $s('timezone', 'UTC'), [
                    'span' => true,
                    'hint' => 'Controls timestamps shown in the panel. Current time: ' . date('M j, Y g:i:s A'),
                ]); ?>
                <?php echo field_select('time_format', 'Time format', [
                    '12' => '12-hour (3:04 PM)', '24' => '24-hour (15:04)',
                ], $s('time_format', '12')); ?>
                <?php echo field_text('provision_base_url', 'Provisioning base URL', $s('provision_base_url'), [
                    'hint' => 'Overrides the default URL used to build device provisioning links.',
                ]); ?>
            </div>
        </div>
    </div>

    <div class="card" id="voicemail-email">
        <div class="card-head"><h2>Voicemail email</h2></div>
        <div class="card-body">
            <div class="form-grid">
                <?php echo field_text('voicemail_email_subject', 'Email subject', $s('voicemail_email_subject', 'New message from ${CALLERID(num)}'), [
                    'span' => true,
                    'hint' => 'Asterisk variable substitution works here, e.g. ${CALLERID(num)}.',
                ]); ?>
                <?php echo field_textarea('voicemail_email_body', 'Email body', $s('voicemail_email_body'), [
                    'rows' => 4, 'span' => true,
                    'hint' => 'Leave blank to use the default body from scripts/asterisk-mail.php.',
                ]); ?>
            </div>
        </div>
    </div>

    <div class="card" id="call-recording">
        <div class="card-head"><h2>Automatic call recording</h2></div>
        <div class="card-body">
            <div class="form-grid">
                <?php echo field_select('recording_mode', 'Recording mode', [
                    'off'      => 'Off',
                    'all'      => 'All calls (inbound, outbound and internal)',
                    'inbound'  => 'Inbound calls only',
                    'outbound' => 'Outbound calls only',
                ], $s('recording_mode', 'off'), [
                    'span' => true,
                    'hint' => 'Recordings are WAV files under the protected Asterisk recording directory.',
                ]); ?>
                <?php echo field_select('recording_start', 'Start recording', [
                    'answered' => 'After the call is answered (conversation only)',
                    'full' => 'From call start (announcement and ringing included)',
                ], $s('recording_start', 'full'), [
                    'span' => true,
                    'hint' => 'After answer starts when the inbound agent or outbound remote party joins the call.',
                ]); ?>
                <?php echo field_select('recording_retention_days', 'Keep recordings for', [
                    '' => 'Keep forever',
                    '7' => '7 days', '15' => '15 days', '30' => '30 days', '60' => '60 days',
                    '90' => '90 days', '180' => '180 days', '365' => '365 days',
                ], $s(\App\Services\RecordingRetention::SETTING_KEY, ''), [
                    'span' => true,
                    'hint' => 'Expired recording files are deleted by the daily cleanup. Call history rows are kept.',
                ]); ?>
            </div>
            <p class="hint mb-0">Call recording laws vary. Enable this only after confirming consent, disclosure and retention requirements for every location involved.</p>
        </div>
    </div>

    <div class="card" id="connection">
        <div class="card-head"><h2>Connection</h2></div>
        <div class="card-body">
            <div class="form-grid">
                <div class="field">
                    <label>AMI host</label>
                    <input type="text" value="<?= e($ami['host'] ?? '') ?>" readonly>
                    <span class="hint">Configured via AMI_HOST in the environment.</span>
                </div>
                <div class="field">
                    <label>AMI port</label>
                    <input type="text" value="<?= e((string) ($ami['port'] ?? 5038)) ?>" readonly>
                </div>
                <div class="field">
                    <label>AMI username</label>
                    <input type="text" value="<?= e($ami['username'] ?? '') ?>" readonly>
                </div>
                <div class="field">
                    <label>AMI secret</label>
                    <input type="text" value="<?= e(mask_secret($ami['secret'] ?? '')) ?>" readonly>
                </div>
            </div>
            <p class="hint mt-3 mb-0">These are read-only here and set through environment variables. See <code>resources/config/asterisk.php</code>.</p>
        </div>
    </div>

    <div class="card">
        <div class="card-foot">
            <span class="muted text-sm">Changes are stored in the panel database.</span>
            <button type="submit" class="btn btn-primary">
                <?= $this->fragment('icons/check') ?> Save settings
            </button>
        </div>
    </div>
</form>
