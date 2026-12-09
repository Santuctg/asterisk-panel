<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

/**
 * Per-tenant call recording retention ("keep recordings for N days").
 *
 * The value lives in the settings table under SETTING_KEY, scoped per
 * tenant with a global (tenant_id NULL) fallback — the same storage the
 * other tenant settings use. Nothing is ever deleted until a tenant has a
 * valid value: absent, empty and out-of-range values all mean keep forever.
 */
final class RecordingRetention
{
    public const SETTING_KEY = 'recording_retention_days';

    /** '' means keep forever; every other value is a day count in days. */
    public const ALLOWED_DAYS = ['', '7', '15', '30', '60', '90', '180', '365'];

    /** Days to keep recordings for a tenant, or null = keep forever. */
    public static function daysFor(Database $db, int $tenantId): ?int
    {
        try {
            $value = $db->scalar(
                'SELECT value FROM settings
                  WHERE `key` = ? AND (tenant_id = ? OR tenant_id IS NULL)
                  ORDER BY CASE WHEN tenant_id IS NULL THEN 1 ELSE 0 END, id DESC
                  LIMIT 1',
                [self::SETTING_KEY, $tenantId]
            );
        } catch (\Throwable) {
            // Missing settings table (bootstrap/migrations) must never crash a caller.
            return null;
        }

        if (!is_string($value) || !in_array($value, self::ALLOWED_DAYS, true) || $value === '') {
            return null;
        }
        return (int) $value;
    }
}