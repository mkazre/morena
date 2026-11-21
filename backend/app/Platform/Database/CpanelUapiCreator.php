<?php

namespace App\Platform\Database;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Shared hosting: cPanel won't let MySQL users run CREATE DATABASE, so new databases are made through cPanel's
 * UAPI, then the platform's database user is given access to them. Three ways to reach UAPI (first one set wins):
 *   1. API token   (CPANEL_API_TOKEN — cPanel → Security → Manage API Tokens, when the host offers it)
 *   2. password    (CPANEL_PASSWORD — the cPanel login; UAPI accepts HTTP Basic auth. Not with cPanel 2FA on.)
 *   3. command     (CPANEL_AUTH=cli — runs the server's own `uapi` program as this account; needs exec allowed)
 *
 *   GET {host}/execute/Mysql/create_database?name=…
 *   GET {host}/execute/Mysql/set_privileges_on_database?user=…&database=…&privileges=ALL PRIVILEGES
 */
class CpanelUapiCreator implements TenantDatabaseCreator
{
    public static function mode(): string
    {
        $c = config('platform.cpanel');

        return match (true) {
            ($c['auth'] ?? '') === 'cli' => 'cli',
            (bool) $c['token'] => 'token',
            (bool) ($c['password'] ?? null) => 'password',
            default => 'none',
        };
    }

    private function call(string $function, array $query): array
    {
        $c = config('platform.cpanel');
        $mode = self::mode();
        if ($mode === 'cli') {
            return $this->cli($function, $query);
        }
        if ($mode === 'none' || ! $c['host'] || ! $c['user']) {
            throw new RuntimeException('cPanel API is not set up: set CPANEL_HOST, CPANEL_USER and CPANEL_API_TOKEN or CPANEL_PASSWORD (or CPANEL_AUTH=cli).');
        }
        $http = $mode === 'token'
            ? Http::withHeaders(['Authorization' => 'cpanel '.$c['user'].':'.$c['token']])
            : Http::withBasicAuth($c['user'], $c['password']);
        $r = $http->timeout(60)->get(rtrim($c['host'], '/').'/execute/Mysql/'.$function, $query);
        $body = $r->json() ?? [];
        if (! $r->successful() || ! ($body['status'] ?? 0)) {
            $why = implode(' ', (array) ($body['errors'] ?? [])) ?: 'HTTP '.$r->status();
            throw new RuntimeException("cPanel {$function} failed: {$why}");
        }

        return $body;
    }

    /** The server's own `uapi` program, run as this cPanel account (no password or token needed). */
    private function cli(string $function, array $query): array
    {
        $bin = config('platform.cpanel.uapi_bin') ?: '/usr/bin/uapi';
        $args = [$bin, '--output=json', 'Mysql', $function];
        foreach ($query as $k => $v) {
            $args[] = $k.'='.$v;
        }
        $result = \Illuminate\Support\Facades\Process::timeout(60)->run($args);
        $json = json_decode($result->output(), true) ?: [];
        $body = $json['result'] ?? [];
        if (! $result->successful() || ! ($body['status'] ?? 0)) {
            $why = implode(' ', (array) ($body['errors'] ?? [])) ?: trim($result->errorOutput()) ?: 'uapi exit '.$result->exitCode();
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
