<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Database;

/**
 * Ensures every tenant has its built-in Admin and User roles as real rows.
 *
 * They used to exist only as fallbacks inside Auth::can(), which meant the
 * Roles page never listed them and there was nothing to edit.
 */
final class TenantRoles
{
    /** slug => display name */
    public const BUILT_IN = ['admin' => 'Admin', 'user' => 'User'];

    public static function ensure(Database $db, int $tenantId): void
    {
        foreach (self::BUILT_IN as $slug => $name) {
            $exists = (int) $db->scalar(
                'SELECT COUNT(*) FROM roles WHERE tenant_id = ? AND (slug = ? OR LOWER(name) = LOWER(?))',
                [$tenantId, $slug, $name]
            );
            if ($exists) {
                continue;
            }
            $db->insert('roles', [
                'tenant_id'   => $tenantId,
                'name'        => $name,
                'slug'        => $slug,
                'permissions' => json_encode(Auth::defaultPermissions($slug), JSON_THROW_ON_ERROR),
                'created_at'  => date('Y-m-d H:i:s'),
            ]);
        }
    }
}
