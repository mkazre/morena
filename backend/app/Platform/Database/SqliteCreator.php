<?php

namespace App\Platform\Database;

/** Local development and tests: one SQLite file per agency. */
class SqliteCreator implements TenantDatabaseCreator
{
    private function file(string $database): string
    {
        return rtrim(config('platform.databases.sqlite_path'), '/\\').DIRECTORY_SEPARATOR.$database.'.sqlite';
    }

    public function create(string $database): void
    {
        $f = $this->file($database);
        is_dir(dirname($f)) || mkdir(dirname($f), 0775, true);
        is_file($f) || touch($f);
    }

    public function exists(string $database): bool
    {
        return is_file($this->file($database));
    }

    public function drop(string $database): void
    {
        is_file($f = $this->file($database)) && @unlink($f);
    }

    public function connection(string $database): array
    {
        // Local/tests only: skip disk syncs (a full set-up is ~100 migrations).
        return ['driver' => 'sqlite', 'database' => $this->file($database), 'prefix' => '', 'foreign_key_constraints' => true, 'journal_mode' => 'memory', 'synchronous' => 'off'];
    }
}
