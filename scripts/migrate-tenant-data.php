#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Merge per-tenant runtime data into the legacy single-instance paths.
 *
 * Per-tenant Asterisk instances kept their own astvarlibdir/astspooldir:
 *   /var/spool/asterisk/tenants/<ctx> voicemail — app_voicemail stores under
 *                                       ${astspooldir}/voicemail — plus the
 *                                       call recordings in monitor/
 *   /var/lib/asterisk/tenants/<ctx>   astdb.sqlite3 (astdbdir) and, should a
 *                                       build root voicemail under
 *                                       astvarlibdir, its voicemail tree too
 *
 * Legacy destinations: /var/spool/asterisk/voicemail,
 * /var/spool/asterisk/monitor, /var/lib/asterisk/astdb.sqlite3.
 *
 * After the Kamailio removal the single instance reads the legacy paths, so
 * this script copies the data over. Run as root with Kamailio and every
 * asterisk@ unit STOPPED (the astdb merge needs a quiet database), before
 * starting the single Asterisk instance.
 *
 * Safe to re-run: destination files are never overwritten and source data is
 * never deleted — only files/keys missing at the destination are copied in.
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}
if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
    fwrite(STDERR, "This script must run as root.\n");
    exit(1);
}

const LIB_ROOT  = '/var/lib/asterisk';
const SPOOL_ROOT = '/var/spool/asterisk';

$ran = static function (string $cmd): array {
    $out = [];
    exec($cmd . ' 2>&1', $out, $rc);
    return [$rc, implode("\n", $out)];
};

/** Recursively copy files that do not exist yet at the destination. */
$mergeCopy = static function (string $src, string $dst) use (&$mergeCopy): array {
    $copied = 0;
    $skipped = 0;
    if (!is_dir($src)) {
        return [0, 0];
    }
    if (!is_dir($dst) && !mkdir($dst, 0750, true) && !is_dir($dst)) {
        fwrite(STDERR, "cannot create {$dst}\n");
        return [0, 0];
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($it as $item) {
        $rel = substr($item->getPathname(), strlen($src));
        $target = $dst . $rel;
        if ($item->isDir()) {
            if (!is_dir($target)) {
                mkdir($target, 0750, true);
            }
            continue;
        }
        if (file_exists($target)) {
            $skipped++;   // never overwrite existing destination data
            continue;
        }
        $parent = dirname($target);
        if (!is_dir($parent)) {
            mkdir($parent, 0750, true);
        }
        if (copy($item->getPathname(), $target)) {   // copy, never move
            $copied++;
        } else {
            fwrite(STDERR, "failed: {$item->getPathname()} -> {$target}\n");
        }
    }
    return [$copied, $skipped];
};

/**
 * Merge one tenant astdb into the legacy astdb without clobbering keys the
 * destination already holds (INSERT OR IGNORE over the primary key).
 *
 * Merging positionally (SELECT *) keeps this independent of the column
 * names Asterisk used when each database was created — named columns have
 * differed between database generations and made the merge fail.
 *
 * Returns [filesCopied, skipped, mergesApplied]: adopting a missing legacy
 * database is a file copy, merging into an existing one is a merge operation.
 */
$mergeAstdb = static function (string $src, string $dst) use ($ran): array {
    if (!is_file($src)) {
        return [0, 0, 0];
    }
    if (!is_file($dst)) {
        // No legacy database yet: adopt the tenant one wholesale.
        return copy($src, $dst) ? [1, 0, 0] : [0, 0, 0];
    }
    [$rc, $err] = $ran(
        'sqlite3 ' . escapeshellarg($dst) .
        ' ' . escapeshellarg(
            "ATTACH DATABASE '" . str_replace("'", "''", $src) . "' AS tenant;" .
            'INSERT OR IGNORE INTO astdb SELECT * FROM tenant.astdb;' .
            'DETACH DATABASE tenant;'
        )
    );
    if ($rc !== 0) {
        fwrite(STDERR, "astdb merge failed for {$src}: {$err}\n");
        return [0, 0, 0];
    }
    return [0, 0, 1];
};

echo "Merging per-tenant runtime data into " . LIB_ROOT . " and " . SPOOL_ROOT . "\n";

if ($ran('pgrep -x asterisk')[0] === 0) {
    fwrite(STDERR, "WARNING: Asterisk appears to be running. Stop Kamailio and all\n");
    fwrite(STDERR, "asterisk@ units first so the astdb merge is not racing a live writer.\n");
}

[$rc, $out] = $ran('command -v sqlite3');
if ($rc !== 0) {
    fwrite(STDERR, "WARNING: sqlite3 CLI not found — astdb merges will be skipped.\n");
}

$totalCopied = 0;
$totalSkipped = 0;
$totalMerged = 0;

// 1. /var/lib/asterisk/tenants/<ctx>: astdb.sqlite3 (+ any lib-rooted voicemail)
foreach (glob(LIB_ROOT . '/tenants/*', GLOB_ONLYDIR) ?: [] as $tenantLib) {
    $ctx = basename($tenantLib);
    echo "tenant {$ctx} (lib):\n";

    [$c, $s] = $mergeCopy($tenantLib . '/voicemail', LIB_ROOT . '/voicemail');
    echo "  voicemail: copied {$c}, skipped {$s}\n";
    $totalCopied += $c;
    $totalSkipped += $s;

    [$c, $s, $m] = $mergeAstdb($tenantLib . '/astdb.sqlite3', LIB_ROOT . '/astdb.sqlite3');
    echo "  astdb: merged {$m}" . ($s ? ", skipped {$s}" : '') . "\n";
    $totalCopied += $c;
    $totalSkipped += $s;
    $totalMerged += $m;
}

// 2. /var/spool/asterisk/tenants/<ctx>: voicemail (the app_voicemail default
//    root is ${astspooldir}/voicemail) and call recordings (monitor/)
foreach (glob(SPOOL_ROOT . '/tenants/*', GLOB_ONLYDIR) ?: [] as $tenantSpool) {
    $ctx = basename($tenantSpool);
    echo "tenant {$ctx} (spool):\n";

    [$c, $s] = $mergeCopy($tenantSpool . '/voicemail', SPOOL_ROOT . '/voicemail');
    echo "  voicemail: copied {$c}, skipped {$s}\n";
    $totalCopied += $c;
    $totalSkipped += $s;

    [$c, $s] = $mergeCopy($tenantSpool . '/monitor', SPOOL_ROOT . '/monitor');
    echo "  recordings: copied {$c}, skipped {$s}\n";
    $totalCopied += $c;
    $totalSkipped += $s;
}

// Runtime data must belong to the user the single instance runs as.
foreach ([LIB_ROOT . '/voicemail', LIB_ROOT . '/astdb.sqlite3', SPOOL_ROOT . '/voicemail', SPOOL_ROOT . '/monitor'] as $path) {
    if (file_exists($path)) {
        $ran('chown -R asterisk:asterisk ' . escapeshellarg($path));
    }
}

echo "Done: {$totalCopied} file(s) copied, {$totalSkipped} already present, {$totalMerged} astdb merge(s) applied. Source data untouched — safe to re-run.\n";
exit(0);
