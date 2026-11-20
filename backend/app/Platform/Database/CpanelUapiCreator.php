<?php

namespace App\Platform\Database;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Shared hosting: cPanel won't let MySQL users run CREATE DATABASE, so new databases are made through cPanel's
 * UAPI with an API token (cPanel → Security → Manage API Tokens), then the platform's database user is given
 * access to them.
 *
 *   GET {host}/execute/Mysql/create_database?name=…
 *   GET {host}/execute/Mysql/set_privileges_on_database?user=…&database=…&privileges=ALL PRIVILEGES
 */
class CpanelUapiCreator implements TenantDatabaseCreator
{
    private function call(string $function, array $query): array
    {
        $c = config('platform.cpanel');
        if (! $c['host'] || ! $c['user'] || ! $c['token']) {
            throw new RuntimeException('cPanel API is not set up (CPANEL_HOST, CPANEL_USER, CPANEL_API_TOKEN).');
        }
        $r = Http::withHeaders(['Authorization' => 'cpanel '.$c['user'].':'.$c['token']])->timeout(60)
            ->get(rtrim($c['host'], '/').'/execute/Mysql/'.$function, $query);
        $body = $r->json() ?? [];
        if (! $r->successful() || ! ($body['status'] ?? 0)) {
            $why = implode(' ', (array) ($body['errors'] ?? [])) ?: 'HTTP '.$r->status();
            throw new RuntimeException("cPanel {$function} failed: {$why}");
        }

        return $body;
    }

    public function create(string $database): void
    {
        if (! $this->exists($database)) {
            $this->call('create_database', ['name' => $database]);
        }
        $this->call('set_privileges_on_database', ['user' => config('platform.databases.username'), 'database' => $database, 'privileges' => 'ALL PRIVILEGES']);
    }

    public function exists(string $database): bool
    {
        $list = $this->call('list_databases', [])['data'] ?? [];

        return collect($list)->contains(fn ($d) => ($d['database'] ?? null) === $database);
    }

    public function drop(string $database): void
    {
        if ($this->exists($database)) {
            $this->call('delete_database', ['name' => $database]);
        }
    }

    public function connection(string $database): array
    {
        return ['database' => $database];
    }
}
