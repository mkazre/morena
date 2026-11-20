<?php

namespace App\Platform\Database;

use Illuminate\Support\Facades\DB;

/** VPS / dedicated MySQL: the central database user needs CREATE and DROP rights. */
class MysqlCreator implements TenantDatabaseCreator
{
    private function safe(string $database): string
    {
        abort_unless(preg_match('/^[A-Za-z0-9_]{1,64}$/', $database), 500, 'Bad database name.');

        return $database;
    }

    public function create(string $database): void
    {
        DB::connection('central')->statement('CREATE DATABASE IF NOT EXISTS `'.$this->safe($database).'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    }

    public function exists(string $database): bool
    {
        return (bool) DB::connection('central')->selectOne('SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = ?', [$database]);
    }

    public function drop(string $database): void
    {
        DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->safe($database).'`');
    }

    public function connection(string $database): array
    {
        return ['database' => $database];
    }
}
