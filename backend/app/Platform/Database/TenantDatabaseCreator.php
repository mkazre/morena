<?php

namespace App\Platform\Database;

/**
 * Creates and drops an agency's database. Swappable so the platform can move from cPanel to a VPS with a config
 * change (TENANT_DB_DRIVER=cpanel → mysql).
 */
interface TenantDatabaseCreator
{
    public function create(string $database): void;

    public function exists(string $database): bool;

    public function drop(string $database): void;

    /** The connection settings (merged over the template connection) that reach this database. */
    public function connection(string $database): array;
}
