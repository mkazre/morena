<?php

namespace App\Platform;

use App\Platform\Database\CpanelUapiCreator;
use App\Platform\Database\MysqlCreator;
use App\Platform\Database\SqliteCreator;
use App\Platform\Database\TenantDatabaseCreator;
use App\Platform\Models\Tenant;
use App\Support\Book;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use InvalidArgumentException;
use Spatie\Permission\PermissionRegistrar;

/**
 * Switches the whole app to one agency: its database (the default connection), its file folder, its cache and
 * sessions (which live in its database), and its web address. Code that runs inside an agency needs no changes.
 */
class Tenancy
{
    private ?Tenant $tenant = null;

    /** Config as it was before any agency was selected. */
    private ?array $original = null;

    public function current(): ?Tenant
    {
        return $this->tenant;
    }

    public function id(): ?string
    {
        return $this->tenant?->id;
    }

    public function active(): bool
    {
        return $this->tenant !== null;
    }

    /** scheme://host[:port]/path for links to the central site or an agency. */
    public static function link(string $host, string $path = ''): string
    {
        $port = config('platform.url_port');

        return config('platform.url_scheme', 'https').'://'.$host.($port ? ':'.$port : '').'/'.ltrim($path, '/');
    }

    public static function enabled(): bool
    {
        return (bool) config('platform.enabled');
    }

    public static function creator(): TenantDatabaseCreator
    {
        return match (config('platform.databases.driver')) {
            'cpanel' => app(CpanelUapiCreator::class),
            'mysql' => app(MysqlCreator::class),
            'sqlite' => app(SqliteCreator::class),
            default => throw new InvalidArgumentException('Unknown TENANT_DB_DRIVER '.config('platform.databases.driver')),
        };
    }

    public function initialize(Tenant $tenant): void
    {
        if ($this->tenant?->is($tenant)) {
            $this->tenant = $tenant; // same agency: keep the freshest copy (plan or status may have changed)

            return;
        }
        $this->original ??= $this->snapshot();
        $o = $this->original;

        // Database: the default connection now points at the agency's own database.
        $default = $o['default'];
        $template = config('database.connections.'.config('platform.databases.template')) ?: $o['connections'][$default];
        config(['database.connections.'.$default => array_merge($template, self::creator()->connection($tenant->database))]);
        DB::purge($default);

        // Files: tenants/{id}/ on the platform's storage zone (local disk: a sub-folder).
        $folder = $tenant->filesFolder();
        foreach ($o['disks'] as $name => $disk) {
            $config = match ($disk['driver'] ?? null) {
                'bunny' => ['root' => trim(($disk['root'] ?? '').'/'.$folder, '/'), 'fallback_root' => null],
                'local' => ['root' => rtrim($disk['root'], '/\\').'/'.$folder] + (isset($disk['url']) ? ['url' => rtrim($disk['url'], '/').'/'.$folder] : []),
                default => ['prefix' => trim(($disk['prefix'] ?? '').'/'.$folder, '/')],
            };
            config(['filesystems.disks.'.$name => array_merge($disk, $config)]);
        }

        // Web address used in emails and links made outside a request (scheduled jobs).
        config(['app.url' => $tenant->url('')]);
        if (app()->runningInConsole()) {
            URL::forceRootUrl(rtrim($tenant->url(''), '/'));
        }
        config(['cache.prefix' => $o['cache_prefix'].'t'.strtolower($tenant->id).'_']);

        $this->tenant = $tenant;
        $this->reset();
    }

    public function end(): void
    {
        if (! $this->tenant || ! $this->original) {
            $this->tenant = null;

            return;
        }
        $o = $this->original;
        config(['database.connections' => $o['connections'], 'filesystems.disks' => $o['disks'], 'app.url' => $o['url'], 'cache.prefix' => $o['cache_prefix']]);
        DB::purge($o['default']);
        if (app()->runningInConsole()) {
            URL::forceRootUrl(null);
        }
        $this->tenant = null;
        $this->reset();
    }

    /** Run something inside an agency, then go back to where we were. */
    public function run(Tenant $tenant, callable $callback): mixed
    {
        $previous = $this->tenant;
        $this->initialize($tenant);
        try {
            return $callback($tenant);
        } finally {
            $previous ? $this->initialize($previous) : $this->end();
        }
    }

    private function snapshot(): array
    {
        return [
            'default' => config('database.default'),
            'connections' => config('database.connections'),
            'disks' => config('filesystems.disks'),
            'url' => config('app.url'),
            'cache_prefix' => (string) config('cache.prefix'),
        ];
    }

    /** Drop everything that was built for the previous agency. */
    private function reset(): void
    {
        Storage::forgetDisk(array_keys(config('filesystems.disks')));
        app('cache')->forgetDriver();
        foreach (array_keys(config('cache.stores')) as $store) {
            app('cache')->forgetDriver($store);
        }
        if (app()->resolved('session')) {
            app('session')->forgetDrivers();
        }
        Auth::forgetGuards();
        // These keep a cache store (and so a database connection) from when they were made: rebuild them.
        app()->forgetInstance(PermissionRegistrar::class);
        \Illuminate\Support\Facades\Facade::clearResolvedInstance(PermissionRegistrar::class);
        // Rate limiter: same named limits, counted in the new cache.
        if (app()->resolved(\Illuminate\Cache\RateLimiter::class)) {
            $old = app(\Illuminate\Cache\RateLimiter::class);
            $new = new \Illuminate\Cache\RateLimiter(app('cache')->driver(config('cache.limiter')));
            foreach ((fn () => $this->limiters)->call($old) as $name => $callback) {
                $new->for($name, $callback);
            }
            app()->instance(\Illuminate\Cache\RateLimiter::class, $new);
            \Illuminate\Support\Facades\Facade::clearResolvedInstance(\Illuminate\Cache\RateLimiter::class);
        }
        Book::set('sales');
    }
}
