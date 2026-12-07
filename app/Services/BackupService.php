<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Config;

/**
 * Creates and restores panel backups.
 *
 * An archive is a tar.gz holding a manifest, the database (a consistent
 * SQLite snapshot or a mysqldump), selected storage directories and,
 * optionally, the generated Asterisk config and call recordings.
 */
final class BackupService
{
    public const FORMAT = 'asterisk-panel-backup';
    public const FORMAT_VERSION = 1;

    private const NAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]*\.tar\.gz$/';
    private const STORAGE_ENTRIES = ['acme', 'provision', 'asterisk'];

    public function __construct(private array $overrides = [])
    {
    }

    /** @param array<string, string> $overrides backup_dir, storage_dir, db_file, asterisk_dir, recording_dir */
    private function path(string $key): string
    {
        if (!empty($this->overrides[$key])) {
            return rtrim((string) $this->overrides[$key], '/');
        }
        return match ($key) {
            'backup_dir'    => BASE_PATH . '/storage/backups',
            'storage_dir'   => BASE_PATH . '/storage',
            'db_file'       => (string) Config::get('database.database', BASE_PATH . '/storage/database/asterisk_panel.sqlite'),
            'asterisk_dir'  => (string) Config::get('asterisk.config_dir', '/etc/asterisk/asterisk_panel'),
            'recording_dir' => (string) Config::get('asterisk.recording_dir', '/var/spool/asterisk/monitor/asterisk-panel'),
            default         => throw new \InvalidArgumentException('Unknown backup path: ' . $key),
        };
    }

    public function backupDirectory(): string
    {
        return $this->path('backup_dir');
    }

    /** Resolve a user-supplied backup name inside the backup directory. */
    public function pathFor(string $name): string
    {
        if (!preg_match(self::NAME_PATTERN, $name) || str_contains($name, '..')) {
            throw new \InvalidArgumentException('Invalid backup file name.');
        }
        return $this->backupDirectory() . '/' . $name;
    }

    /** @return array{name: string, size: int, manifest: array} */
    public function create(array $options = []): array
    {
        $backupDir = $this->backupDirectory();
        if (!is_dir($backupDir) && !mkdir($backupDir, 0700, true) && !is_dir($backupDir)) {
            throw new \RuntimeException('Unable to create the backup directory.');
        }
        $includeAsterisk = (bool) ($options['include_asterisk'] ?? true);
        $includeRecordings = (bool) ($options['include_recordings'] ?? false);
        $staging = $backupDir . '/.tmp-' . bin2hex(random_bytes(6));
        if (!mkdir($staging, 0700, true)) {
            throw new \RuntimeException('Unable to create a backup staging directory.');
        }
        try {
            $includes = ['database' => '', 'storage' => [], 'asterisk' => false, 'recordings' => false];
            $driver = (string) Config::get('database.driver', 'sqlite');
            if ($driver === 'sqlite') {
                $pdo = App::getInstance()->db()->pdo();
                $pdo->exec('VACUUM INTO ' . $pdo->quote($staging . '/database.sqlite'));
                $includes['database'] = 'database.sqlite';
            } else {
                file_put_contents($staging . '/database.sql', $this->dumpMysql());
                $includes['database'] = 'database.sql';
            }

            $storage = $this->path('storage_dir');
            foreach (self::STORAGE_ENTRIES as $entry) {
                if (!is_dir($storage . '/' . $entry)) {
                    continue;
                }
                $this->copyTree($storage . '/' . $entry, $staging . '/storage/' . $entry);
                $includes['storage'][] = $entry;
            }
            if ($includeAsterisk && is_dir($this->path('asterisk_dir'))) {
                $this->copyTree($this->path('asterisk_dir'), $staging . '/asterisk');
                $includes['asterisk'] = true;
            }
            if ($includeRecordings) {
                $recordings = $this->path('recording_dir');
                if (!is_dir($recordings) || !is_readable($recordings)) {
                    throw new \RuntimeException('Call recordings are not readable by this user; run the CLI backup as root.');
                }
                $this->copyTree($recordings, $staging . '/recordings');
                $includes['recordings'] = true;
            }

            $manifest = [
                'format'         => self::FORMAT,
                'format_version' => self::FORMAT_VERSION,
                'app'            => 'asterisk-panel',
                'version'        => (string) Config::get('app.version', ''),
                'created_at'     => date(DATE_ATOM),
                'db_driver'      => $driver,
                'includes'       => $includes,
            ];
            file_put_contents(
                $staging . '/manifest.json',
                json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL
            );

            $entries = ['manifest.json'];
            if ($includes['database'] !== '') { $entries[] = $includes['database']; }
            if ($includes['storage'] !== []) { $entries[] = 'storage'; }
            if ($includes['asterisk']) { $entries[] = 'asterisk'; }
            if ($includes['recordings']) { $entries[] = 'recordings'; }

            $name = 'asterisk-panel-' . date('Ymd-His') . '-' . bin2hex(random_bytes(2)) . '.tar.gz';
            $archive = $backupDir . '/' . $name;
            $this->run(array_merge(['tar', '-czf', $archive, '-C', $staging], $entries));
            chmod($archive, 0600);
            return ['name' => $name, 'size' => (int) filesize($archive), 'manifest' => $manifest];
        } finally {
            $this->removeTree($staging);
        }
    }

    /** @return list<array{name: string, size: int, created_at: string, version: string, includes: array, valid: bool}> */
    public function list(): array
    {
        $dir = $this->backupDirectory();
        if (!is_dir($dir)) {
            return [];
        }
        $items = [];
        foreach (glob($dir . '/*.tar.gz') ?: [] as $file) {
            $manifest = [];
            try {
                $manifest = $this->manifestOf($file);
            } catch (\Throwable) {
                // Unreadable archives stay listed so an operator can remove them.
            }
            $items[] = [
                'name'       => basename($file),
                'size'       => (int) filesize($file),
                'created_at' => (string) ($manifest['created_at'] ?? date(DATE_ATOM, (int) filemtime($file))),
                'version'    => (string) ($manifest['version'] ?? ''),
                'includes'   => is_array($manifest['includes'] ?? null) ? $manifest['includes'] : [],
                'valid'      => ($manifest['format'] ?? '') === self::FORMAT,
            ];
        }
        usort($items, static fn (array $a, array $b): int => strcmp($b['name'], $a['name']));
        return $items;
    }

    public function delete(string $name): void
    {
        $file = $this->pathFor($name);
        if (!is_file($file) || !unlink($file)) {
            throw new \RuntimeException('Unable to delete the backup file.');
        }
    }

    /** @return array{restored: string, version: string, pre_restore_backup: string} */
    public function restore(string $name, array $options = []): array
    {
        $archive = $this->pathFor($name);
        if (!is_file($archive)) {
            throw new \RuntimeException('Backup file not found.');
        }
        $staging = $this->backupDirectory() . '/.restore-' . bin2hex(random_bytes(6));
        if (!mkdir($staging, 0700, true)) {
            throw new \RuntimeException('Unable to create a restore staging directory.');
        }
        try {
            foreach ($this->archiveEntries($archive) as $entry) {
                if (!$this->allowedEntry($entry)) {
                    throw new \RuntimeException('The archive contains an unexpected entry: ' . $entry);
                }
            }
            $this->run(['tar', '-xzf', $archive, '-C', $staging]);
            $stagingRoot = realpath($staging);
            foreach ($this->allEntries($staging) as $entry) {
                $real = realpath($entry);
                if (is_link($entry) || $real === false || $stagingRoot === false || !str_starts_with($real, $stagingRoot . '/')) {
                    throw new \RuntimeException('The archive extracts outside the staging directory.');
                }
            }

            $manifest = json_decode((string) @file_get_contents($staging . '/manifest.json'), true);
            if (!is_array($manifest) || ($manifest['format'] ?? '') !== self::FORMAT) {
                throw new \RuntimeException('This file is not an Asterisk Panel backup.');
            }
            if ((int) ($manifest['format_version'] ?? 0) > self::FORMAT_VERSION) {
                throw new \RuntimeException('This backup was created by a newer panel version.');
            }
            $installed = (string) Config::get('app.version', '');
            $backupVersion = (string) ($manifest['version'] ?? '');
            if (empty($options['force']) && $backupVersion !== $installed) {
                throw new \RuntimeException("Backup version {$backupVersion} differs from the installed {$installed}; update the panel first or force the restore.");
            }

            $preRestore = $this->create(['include_asterisk' => true]);

            $driver = (string) Config::get('database.driver', 'sqlite');
            if ($driver === 'sqlite') {
                $restoredDb = $staging . '/database.sqlite';
                if (!is_file($restoredDb) || !str_starts_with((string) file_get_contents($restoredDb, false, null, 0, 16), 'SQLite format 3')) {
                    throw new \RuntimeException('The archive does not contain a valid SQLite database.');
                }
                $target = $this->path('db_file');
                $this->checkpoint();
                $pending = $target . '.restore';
                if (!copy($restoredDb, $pending)) {
                    throw new \RuntimeException('Unable to stage the restored database.');
                }
                @chmod($pending, fileperms($target) ?: 0660);
                if (!rename($pending, $target)) {
                    @unlink($pending);
                    throw new \RuntimeException('Unable to activate the restored database.');
                }
                @unlink($target . '-wal');
                @unlink($target . '-shm');
            } else {
                if (!is_file($staging . '/database.sql')) {
                    throw new \RuntimeException('The archive does not contain a MySQL dump.');
                }
                $this->importMysql($staging . '/database.sql');
            }

            $storage = $this->path('storage_dir');
            foreach (self::STORAGE_ENTRIES as $entry) {
                if (is_dir($staging . '/storage/' . $entry)) {
                    $this->replaceTree($staging . '/storage/' . $entry, $storage . '/' . $entry);
                }
            }
            if (is_dir($staging . '/asterisk')) {
                $this->replaceTree($staging . '/asterisk', $this->path('asterisk_dir'));
            }
            if (is_dir($staging . '/recordings')) {
                $recordings = $this->path('recording_dir');
                if (!is_writable($recordings) && !is_writable(dirname($recordings))) {
                    throw new \RuntimeException('Call recordings cannot be restored by this user; run the CLI restore as root.');
                }
                $this->replaceTree($staging . '/recordings', $recordings);
            }

            return [
                'restored'           => $name,
                'version'            => $backupVersion,
                'pre_restore_backup' => $preRestore['name'],
            ];
        } finally {
            $this->removeTree($staging);
        }
    }

    private function manifestOf(string $archive): array
    {
        $decoded = json_decode($this->run(['tar', '-xOzf', $archive, 'manifest.json']), true);
        return is_array($decoded) ? $decoded : [];
    }

    /** @return list<string> */
    private function archiveEntries(string $archive): array
    {
        return array_values(array_filter(
            preg_split('/\R/', $this->run(['tar', '-tzf', $archive])) ?: [],
            static fn (string $entry): bool => $entry !== ''
        ));
    }

    private function allowedEntry(string $entry): bool
    {
        while (str_starts_with($entry, './')) {
            $entry = substr($entry, 2);
        }
        $entry = rtrim($entry, '/');
        if ($entry === '' || str_starts_with($entry, '/') || in_array('..', explode('/', $entry), true)) {
            return false;
        }
        return $entry === 'manifest.json'
            || $entry === 'database.sqlite'
            || $entry === 'database.sql'
            || $entry === 'storage' || str_starts_with($entry, 'storage/')
            || $entry === 'asterisk' || str_starts_with($entry, 'asterisk/')
            || $entry === 'recordings' || str_starts_with($entry, 'recordings/');
    }

    private function checkpoint(): void
    {
        try {
            App::getInstance()->db()->pdo()->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        } catch (\Throwable) {
            // A checkpoint failure must not block the restore; the WAL files are removed below.
        }
    }

    private function dumpMysql(): string
    {
        return $this->run([
            'mysqldump', '--single-transaction', '--quick',
            '--host=' . (string) Config::get('database.host', '127.0.0.1'),
            '--port=' . (int) Config::get('database.port', 3306),
            '--user=' . (string) Config::get('database.username', 'asterisk'),
            (string) Config::get('database.database', ''),
        ], ['MYSQL_PWD' => (string) Config::get('database.password', '')]);
    }

    private function importMysql(string $dump): void
    {
        $this->run([
            'mysql',
            '--host=' . (string) Config::get('database.host', '127.0.0.1'),
            '--port=' . (int) Config::get('database.port', 3306),
            '--user=' . (string) Config::get('database.username', 'asterisk'),
            (string) Config::get('database.database', ''),
        ], ['MYSQL_PWD' => (string) Config::get('database.password', '')], $dump);
    }

    private function run(array $command, array $env = [], ?string $stdin = null): string
    {
        $descriptors = [
            0 => $stdin !== null ? ['file', $stdin, 'r'] : ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $processEnv = $env === [] ? null : array_merge(['PATH' => (string) getenv('PATH')], $env);
        $process = proc_open($command, $descriptors, $pipes, null, $processEnv);
        if (!is_resource($process)) {
            throw new \RuntimeException('Unable to run: ' . $command[0]);
        }
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        if ($exit !== 0) {
            throw new \RuntimeException(trim(($stderr !== '' ? $stderr : $stdout) ?: 'Command failed: ' . implode(' ', $command)));
        }
        return $stdout;
    }

    private function copyTree(string $source, string $target): void
    {
        if (!is_dir($target) && !mkdir($target, 0700, true) && !is_dir($target)) {
            throw new \RuntimeException('Unable to create ' . $target);
        }
        $rootReal = realpath($source);
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $item) {
            $destination = $target . '/' . $iterator->getSubPathname();
            if ($item->isLink()) {
                $real = realpath($item->getPathname());
                if ($real !== false && $rootReal !== false && str_starts_with($real, $rootReal . '/') && is_file($real)) {
                    copy($real, $destination);
                }
            } elseif ($item->isDir()) {
                if (!is_dir($destination) && !mkdir($destination, 0700, true) && !is_dir($destination)) {
                    throw new \RuntimeException('Unable to create ' . $destination);
                }
            } else {
                copy($item->getPathname(), $destination);
            }
        }
    }

    private function replaceTree(string $source, string $target): void
    {
        $pending = $target . '.restore';
        $this->removeTree($pending);
        $this->copyTree($source, $pending);
        $this->removeTree($target);
        if (!rename($pending, $target)) {
            throw new \RuntimeException('Unable to activate restored data at ' . $target);
        }
    }

    /** @return list<string> */
    private function allEntries(string $dir): array
    {
        $entries = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $item) {
            $entries[] = $item->getPathname();
        }
        return $entries;
    }

    private function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($path);
    }
}
