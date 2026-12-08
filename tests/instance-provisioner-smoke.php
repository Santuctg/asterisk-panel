<?php
declare(strict_types=1);
define('BASE_PATH', dirname(__DIR__));
define('PUBLIC_PATH', BASE_PATH . '/public');
putenv('DB_DRIVER=sqlite'); putenv('DB_NAME=:memory:');
require BASE_PATH . '/app/bootstrap.php';
$app = App\Core\App::getInstance(); $app->boot(); $db = $app->db();
foreach (require BASE_PATH . '/resources/config/schema.php' as $sql) { $db->exec($sql); }

$check = static function (bool $ok, string $label): void {
    if (!$ok) { throw new RuntimeException('FAIL: ' . $label); }
    echo 'PASS: ' . $label . PHP_EOL;
};

$tid = $db->insert('tenants', ['name' => 'Acme', 'context' => 'acme', 'domain' => 'acme.example.com', 'sip_port' => 5070, 'enabled' => 1]);
App\Services\Asterisk\AsteriskInstance::ensureForTenant($tid);
$instance = App\Services\Asterisk\AsteriskInstance::forTenant($tid);
$tenant = $db->one('SELECT * FROM tenants WHERE id = ?', [$tid]);
$p = new App\Services\Asterisk\InstanceProvisioner($instance, $tenant);

$check($p->serviceName() === 'asterisk@acme', 'instance service name is derived from the tenant context');
$check($p->spoolDir() === '/var/spool/asterisk/tenants/acme', 'instance keeps its own spool directory');

$conf = $p->asteriskConf();
$check(str_contains($conf, 'astetcdir => /etc/asterisk/tenants/acme')
    && str_contains($conf, 'astrundir => /run/asterisk/tenants/acme')
    && str_contains($conf, 'astspooldir => /var/spool/asterisk/tenants/acme')
    && str_contains($conf, 'runuser = asterisk'),
    'asterisk.conf points every directory at the instance');

$mgr = $p->managerConf();
$check(str_contains($mgr, 'bindaddr = 127.0.0.1')
    && str_contains($mgr, 'port = ' . $instance->ami()['port'])
    && str_contains($mgr, 'permit = 127.0.0.1/255.255.255.255'),
    'manager.conf exposes AMI on loopback only');

$check(str_contains($p->httpConf(), 'bindport = ' . $instance->httpPort()), 'http.conf uses the instance HTTP port');
[$rtpStart, $rtpEnd] = $instance->rtpRange();
$check(str_contains($p->rtpConf(), "rtpstart = {$rtpStart}") && str_contains($p->rtpConf(), "rtpend = {$rtpEnd}"),
    'rtp.conf uses the instance RTP range');
$check(str_contains($p->modulesConf(), 'autoload=yes')
    && str_contains($p->modulesConf(), 'noload => chan_iax2.so'),
    'modules.conf auto-loads and keeps unused modules off');

$main = $p->mainConfigs();
$check(str_contains($main['pjsip.conf'], '#include asterisk_panel/pjsip_base.conf')
    && str_contains($main['pjsip.conf'], '#include asterisk_panel/pjsip_endpoints.conf')
    && str_contains($main['pjsip.conf'], '#include asterisk_panel/pjsip_trunks.conf'),
    'pjsip.conf loads the generated endpoint and trunk files');
$check(str_contains($main['extensions.conf'], '#include asterisk_panel/dialplan.conf'),
    'extensions.conf loads the generated dialplan');
$check(str_contains($main['manager.conf'], 'port = ' . $instance->ami()['port']),
    'mainConfigs ships the instance AMI settings');
$check(str_contains($main['voicemail.conf'], '#include asterisk_panel/voicemail.conf'),
    'voicemail.conf loads the generated mailboxes');

$unit = $p->systemdUnit();
$check(str_contains($unit, 'ExecStart=/usr/sbin/asterisk -f -U asterisk -G asterisk -C /etc/asterisk/tenants/%i/asterisk.conf'),
    'systemd template starts Asterisk with the instance config');
$check(!str_contains($unit, 'User=asterisk'),
    'the unit lets Asterisk drop privileges itself instead of forcing User=');

$dirs = $p->requiredDirectories();
$check(($dirs[0][0] ?? '') === '/etc/asterisk/tenants' && ($dirs[0][1] ?? 0) === 0755 && ($dirs[0][2] ?? '') === 'root',
    'the instance parent directory stays traversable by Asterisk');
$check(in_array(['/run/asterisk/tenants', 0755, 'asterisk', 'asterisk'], $dirs, true)
    && in_array(['/var/lib/asterisk/tenants', 0755, 'asterisk', 'asterisk'], $dirs, true)
    && in_array(['/var/spool/asterisk/tenants', 0755, 'asterisk', 'asterisk'], $dirs, true),
    'every runtime parent directory is owned by Asterisk');
$check(in_array(['/etc/asterisk/tenants/acme/asterisk_panel', 02775, 'www-data', 'asterisk'], $dirs, true),
    'the managed config directory stays web-writable');
$check(in_array(['/var/lib/asterisk/moh/acme/default', 0755, 'asterisk', 'asterisk'], $dirs, true),
    'the instance music-on-hold directory is created');
$check(str_contains($p->tmpfilesConf(), 'd /run/asterisk/tenants/acme 0750 asterisk asterisk -'),
    'tmpfiles recreates the runtime directory after a reboot');

$fixture = tempnam(sys_get_temp_dir(), 'astconf');
file_put_contents($fixture, "[directories]\nastmoddir => /usr/lib/x86_64-linux-gnu/asterisk/modules\nastdatadir => /usr/share/asterisk\nastagidir => /usr/share/asterisk/agi-bin\nastsbindir => /usr/sbin\n");
$distro = $p->distroDirectories($fixture);
$check(($distro['astmoddir'] ?? '') === '/usr/lib/x86_64-linux-gnu/asterisk/modules'
    && ($distro['astdatadir'] ?? '') === '/usr/share/asterisk',
    'the distro module and data directories are reused');
unlink($fixture);

$script = file_get_contents(BASE_PATH . '/scripts/install-asterisk-instance.php');
$check(str_contains($script, 'systemctl') && str_contains($script, 'ufw'),
    'the installer starts the instance and opens its firewall ports');
$check(str_contains($script, 'InstanceProvisioner') && str_contains($script, 'ConfigGenerator'),
    'the installer provisions the instance and generates its panel config');

// Every instance writes its own CDR CSV; one wrapper must import them all.
$check(is_file(BASE_PATH . '/scripts/import-cdr-all.sh'), 'the multi-instance CDR import wrapper exists');
$installer = file_get_contents(BASE_PATH . '/scripts/install-server-ubuntu.sh');
$helper = file_get_contents(BASE_PATH . '/scripts/update-helper.sh');
$check(str_contains($installer, 'import-cdr-all.sh') && str_contains($helper, 'import-cdr-all.sh'),
    'the CDR services run the multi-instance importer');

echo "Instance provisioner smoke checks passed.\n";
