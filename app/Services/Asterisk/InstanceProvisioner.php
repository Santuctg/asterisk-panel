<?php

declare(strict_types=1);

namespace App\Services\Asterisk;

use App\Core\Config;

/**
 * Renders and installs everything a tenant's own Asterisk instance needs.
 *
 * Layout mirrors the legacy install:
 *   <root>/asterisk.conf          astetcdir for this instance
 *   <root>/pjsip.conf ...         includes of the generated files
 *   <root>/asterisk_panel/        managed by ConfigGenerator (www-data)
 */
final class InstanceProvisioner
{
    public function __construct(private AsteriskInstance $instance, private array $tenant)
    {
    }

    public function context(): string
    {
        $context = (string) ($this->tenant['context'] ?? 'tenant');
        return preg_replace('/[^A-Za-z0-9_-]/', '_', $context) ?: 'tenant';
    }

    public function rootDir(): string { return $this->instance->rootDir(); }
    public function configDir(): string { return $this->instance->configDir(); }
    public function spoolDir(): string { return '/var/spool/asterisk/tenants/' . $this->context(); }
    public function libraryDir(): string { return '/var/lib/asterisk/tenants/' . $this->context(); }
    public function logDir(): string { return '/var/log/asterisk/tenants/' . $this->context(); }
    public function runDir(): string { return '/run/asterisk/tenants/' . $this->context(); }
    public function serviceName(): string { return 'asterisk@' . $this->context(); }

    /**
     * Reuse the distro's own directory layout (modules live under a multiarch
     * path on Debian/Ubuntu). Falls back to the common defaults.
     *
     * @return array<string, string>
     */
    public function distroDirectories(?string $confPath = null): array
    {
        $dirs = [
            'astmoddir'  => '/usr/lib/asterisk/modules',
            'astdatadir' => '/usr/share/asterisk',
            'astagidir'  => '/usr/share/asterisk/agi-bin',
            'astsbindir' => '/usr/sbin',
        ];
        $confPath ??= '/etc/asterisk/asterisk.conf';
        if (!is_readable($confPath)) {
            return $dirs;
        }
        foreach (preg_split('/\R/', (string) file_get_contents($confPath)) ?: [] as $line) {
            if (preg_match('/^\s*([a-z_]+)\s*=>\s*(\S+)\s*$/', $line, $m) && isset($dirs[$m[1]])) {
                $dirs[$m[1]] = $m[2];
            }
        }
        return $dirs;
    }

    public function asteriskConf(): string
    {
        $distro = $this->distroDirectories();
        return <<<CONF
[directories]
astetcdir => {$this->rootDir()}
astmoddir => {$distro['astmoddir']}
astvarlibdir => {$this->libraryDir()}
astdbdir => {$this->libraryDir()}
astkeydir => {$this->libraryDir()}
astdatadir => {$distro['astdatadir']}
astagidir => {$distro['astagidir']}
astspooldir => {$this->spoolDir()}
astrundir => {$this->runDir()}
astlogdir => {$this->logDir()}
astsbindir => {$distro['astsbindir']}

[options]
runuser = asterisk
rungroup = asterisk
verbose = 2
CONF . "\n";
    }

    public function managerConf(): string
    {
        $ami = $this->instance->ami();
        return <<<CONF
[general]
enabled = yes
webenabled = no
bindaddr = 127.0.0.1
port = {$ami['port']}

[{$ami['username']}]
secret = {$ami['secret']}
deny = 0.0.0.0/0.0.0.0
permit = 127.0.0.1/255.255.255.255
read = all
write = all
CONF . "\n";
    }

    public function httpConf(): string
    {
        return <<<CONF
[general]
enabled = yes
bindaddr = 127.0.0.1
bindport = {$this->instance->httpPort()}
CONF . "\n";
    }

    public function rtpConf(): string
    {
        [$start, $end] = $this->instance->rtpRange();
        return <<<CONF
[general]
rtpstart = {$start}
rtpend = {$end}
CONF . "\n";
    }

    public function loggerConf(): string
    {
        return <<<CONF
[general]

[logfiles]
console => notice,warning,error
messages => notice,warning,error
security => security
CONF . "\n";
    }

    public function modulesConf(): string
    {
        // Same exclusions as the main installer: no unused IAX2 listener and
        // no competing voicemail storage backends.
        return <<<CONF
[modules]
autoload=yes
noload => chan_iax2.so
noload => app_voicemail.so
noload => app_voicemail_odbc.so
CONF . "\n";
    }

    /** @return array<string,string> every file under the instance root */
    public function mainConfigs(): array
    {
        $mailcmd = (string) Config::get('asterisk.voicemail.mailcmd', '/usr/bin/php ' . BASE_PATH . '/scripts/asterisk-mail.php');
        $serveremail = (string) Config::get('asterisk.voicemail.serveremail', 'asterisk@localhost');
        $attach = (string) Config::get('asterisk.voicemail.attach', 'yes');

        return [
            'asterisk.conf' => $this->asteriskConf(),
            'manager.conf' => $this->managerConf(),
            'http.conf' => $this->httpConf(),
            'rtp.conf' => $this->rtpConf(),
            'logger.conf' => $this->loggerConf(),
            'modules.conf' => $this->modulesConf(),

            'pjsip.conf' => <<<CONF
; PJSIP for tenant {$this->context()}
#include asterisk_panel/pjsip_base.conf
#include asterisk_panel/pjsip_endpoints.conf
#include asterisk_panel/pjsip_trunks.conf
CONF,
            'extensions.conf' => <<<CONF
[general]
static = yes
writeprotect = no
clearglobalvars = no

#include asterisk_panel/dialplan.conf
CONF,
            'voicemail.conf' => <<<CONF
[general]
format = wav49|gsm|wav
serveremail = {$serveremail}
attach = {$attach}
mailcmd = {$mailcmd}
maxsecs = 180
minsecs = 3
maxmsg = 100

#include asterisk_panel/voicemail.conf
CONF,
            'queues.conf' => "[general]\n#include asterisk_panel/queues.conf\n",
            'res_parking.conf' => "#include asterisk_panel/parking.conf\n",
            'musiconhold.conf' => "#include asterisk_panel/musiconhold.conf\n",
            'confbridge.conf' => "#include asterisk_panel/confbridge.conf\n",
            'cdr.conf' => "#include asterisk_panel/cdr.conf\n",
            'cdr_csv.conf' => "#include asterisk_panel/cdr_csv.conf\n",
        ];
    }

    public function systemdUnit(): string
    {
        // Asterisk runs as root and drops privileges itself (-U/-G), exactly
        // like the distro unit; forcing User= breaks capability installation
        // and the instance cannot bind privileged resources.
        return <<<UNIT
[Unit]
Description=Asterisk PBX instance (%i)
After=network.target

[Service]
Type=simple
ExecStart=/usr/sbin/asterisk -f -U asterisk -G asterisk -C /etc/asterisk/tenants/%i/asterisk.conf
ExecReload=/usr/sbin/asterisk -C /etc/asterisk/tenants/%i/asterisk.conf -rx 'core reload'
Restart=on-failure
RestartSec=5

[Install]
WantedBy=multi-user.target
UNIT . "\n";
    }

    /** @return list<array{0: string, 1: int, 2: string, 3: string}> dir, mode, owner, group */
    public function requiredDirectories(): array
    {
        $mohRoot = rtrim((string) Config::get('asterisk.moh_path', '/var/lib/asterisk/moh'), '/');
        return [
            // mkdir -p creates every missing parent as root:root 0750, which
            // locks the Asterisk user out of the directories below it.
            [dirname($this->rootDir()), 0755, 'root', 'root'],
            [$this->rootDir(), 0750, 'root', 'asterisk'],
            [$this->configDir(), 02775, 'www-data', 'asterisk'],
            [dirname($this->spoolDir()), 0755, 'asterisk', 'asterisk'],
            [$this->spoolDir(), 02770, 'asterisk', 'asterisk'],
            [dirname($this->libraryDir()), 0755, 'asterisk', 'asterisk'],
            [$this->libraryDir(), 0750, 'asterisk', 'asterisk'],
            [dirname($this->logDir()), 0755, 'asterisk', 'asterisk'],
            [$this->logDir(), 0750, 'asterisk', 'asterisk'],
            [dirname($this->runDir()), 0755, 'asterisk', 'asterisk'],
            [$this->runDir(), 0750, 'asterisk', 'asterisk'],
            // Music-on-hold files are read from the shared sounds tree.
            [$mohRoot . '/' . $this->context(), 0755, 'asterisk', 'asterisk'],
            [$mohRoot . '/' . $this->context() . '/default', 0755, 'asterisk', 'asterisk'],
        ];
    }

    /** systemd-tmpfiles snippet re-creating the runtime directory after a reboot. */
    public function tmpfilesConf(): string
    {
        return "d /run/asterisk/tenants 0755 asterisk asterisk -\n"
            . "d {$this->runDir()} 0750 asterisk asterisk -\n";
    }

    /** @return list<string> written files (root only) */
    public function provision(): array
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            throw new \RuntimeException('Instance provisioning must run as root.');
        }
        foreach ($this->requiredDirectories() as [$dir, $mode, $owner, $group]) {
            if (!is_dir($dir) && !mkdir($dir, $mode, true) && !is_dir($dir)) {
                throw new \RuntimeException('Unable to create ' . $dir);
            }
            chown($dir, $owner);
            chgrp($dir, $group);
            chmod($dir, $mode);
        }

        $written = [];
        foreach ($this->mainConfigs() as $name => $content) {
            $path = $this->rootDir() . '/' . $name;
            if (file_put_contents($path, $content) === false) {
                throw new \RuntimeException('Unable to write ' . $path);
            }
            chown($path, 'root');
            chgrp($path, 'asterisk');
            chmod($path, 0640);
            $written[] = $path;
        }

        $base = $this->configDir() . '/pjsip_base.conf';
        if (!is_file($base)) {
            if (!copy(BASE_PATH . '/resources/deploy/asterisk/pjsip-base.conf', $base)) {
                throw new \RuntimeException('Unable to install pjsip_base.conf.');
            }
            chown($base, 'www-data');
            chgrp($base, 'asterisk');
            chmod($base, 0640);
            $written[] = $base;
        }

        $unit = '/etc/systemd/system/asterisk@.service';
        if (file_put_contents($unit, $this->systemdUnit()) === false) {
            throw new \RuntimeException('Unable to write ' . $unit);
        }
        chmod($unit, 0644);
        $written[] = $unit;

        $tmpfiles = '/etc/tmpfiles.d/asterisk-panel-' . $this->context() . '.conf';
        if (file_put_contents($tmpfiles, $this->tmpfilesConf()) === false) {
            throw new \RuntimeException('Unable to write ' . $tmpfiles);
        }
        chmod($tmpfiles, 0644);
        @shell_exec('systemd-tmpfiles --create ' . escapeshellarg($tmpfiles) . ' 2>/dev/null');
        $written[] = $tmpfiles;

        return $written;
    }
}
