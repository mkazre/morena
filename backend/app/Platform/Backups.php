<?php

namespace App\Platform;

use App\Platform\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Per-agency database backups: a gzipped SQL dump written in plain PHP (works on shared hosting where mysqldump is
 * blocked), stored on the "backups" disk at tenants/{id}/backups/YYYY-MM-DD-His.sql.gz — a separate Bunny zone in
 * production (BACKUP_*), never the agencies' own file storage. Restore: gunzip and import into an empty database.
 */
class Backups
{
    public function __construct(private Tenancy $tenancy) {}

    public function folder(Tenant $t): string
    {
        return 'tenants/'.strtolower($t->id).'/backups';
    }

    /** Dump one agency; returns the stored path and its size in bytes. */
    public function backup(Tenant $t): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'bkp');
        $gz = gzopen($tmp, 'wb6');
        if (! $gz) {
            throw new RuntimeException('Cannot write a temporary file for the backup.');
        }
        try {
            $this->tenancy->run($t, fn () => $this->dump($gz, $t));
        } finally {
            gzclose($gz);
        }
        $path = $this->folder($t).'/'.now()->format('Y-m-d-His').'.sql.gz';
        $in = fopen($tmp, 'rb');
        Storage::disk('backups')->writeStream($path, $in);
        is_resource($in) && fclose($in);
        $size = filesize($tmp);
        @unlink($tmp);
        $t->log('backup', 'Database backed up ('.round($size / 1024).' KB)');

        return [$path, $size];
    }

    /** @param resource $gz */
    private function dump($gz, Tenant $t): void
    {
        $db = DB::connection();
        $mysql = $db->getDriverName() !== 'sqlite';
        gzwrite($gz, '-- '.config('platform.product_name').' backup of '.$t->host().' ('.$t->database.') at '.now()->toIso8601String()."\n");
        if ($mysql) {
            gzwrite($gz, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n");
        }
        $tables = $mysql
            ? array_map(fn ($r) => array_values((array) $r)[0], $db->select('SHOW TABLES'))
            : array_column(array_map(fn ($r) => (array) $r, $db->select("select name from sqlite_master where type = 'table' and name not like 'sqlite_%'")), 'name');
        foreach ($tables as $table) {
            $q = $mysql ? '`'.str_replace('`', '``', $table).'`' : '"'.str_replace('"', '""', $table).'"';
            $create = $mysql
                ? array_values((array) $db->selectOne('SHOW CREATE TABLE '.$q))[1]
                : $db->selectOne("select sql from sqlite_master where type = 'table' and name = ?", [$table])->sql;
            gzwrite($gz, "\nDROP TABLE IF EXISTS {$q};\n{$create};\n");
            $offset = 0;
            do {
                $rows = $db->select("select * from {$q} limit 500 offset {$offset}");
                if ($rows) {
                    $cols = implode(',', array_map(fn ($c) => $mysql ? '`'.$c.'`' : '"'.$c.'"', array_keys((array) $rows[0])));
                    $values = array_map(fn ($r) => '('.implode(',', array_map(fn ($v) => $v === null ? 'NULL' : (is_int($v) || is_float($v) ? (string) $v : $db->getPdo()->quote((string) $v)), (array) $r)).')', $rows);
                    gzwrite($gz, "INSERT INTO {$q} ({$cols}) VALUES\n".implode(",\n", $values).";\n");
                }
                $offset += 500;
            } while (count($rows) === 500);
        }
        if ($mysql) {
            gzwrite($gz, "SET FOREIGN_KEY_CHECKS=1;\n");
        }
    }

    /** Keep the newest $days days of backups (at least the latest one). */
    public function prune(Tenant $t, int $days): int
    {
        $files = collect(Storage::disk('backups')->files($this->folder($t)))->sort()->values();
        $cut = now()->subDays($days)->format('Y-m-d');
        $old = $files->slice(0, max(0, $files->count() - 1))->filter(fn ($f) => substr(basename($f), 0, 10) < $cut);
        $old->each(fn ($f) => Storage::disk('backups')->delete($f));

        return $old->count();
    }
}
