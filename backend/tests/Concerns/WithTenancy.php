<?php

namespace Tests\Concerns;

use App\Platform\Models\Plan;
use App\Platform\Models\Tenant;
use App\Platform\Provisioner;
use App\Platform\Tenancy;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Platform mode for a test: central database in memory, each agency an SQLite file in the temp folder
 * (outside OneDrive — much faster), agencies at {slug}.crm.test.
 */
trait WithTenancy
{
    protected string $dir;

    protected function setUpTenancy(): void
    {
        $this->dir = sys_get_temp_dir().'/crm-tenancy-'.uniqid();
        File::ensureDirectoryExists($this->dir.'/files');
        config([
            'platform.enabled' => true,
            'platform.central_domain' => 'crm.test',
            'platform.databases.driver' => 'sqlite',
            'platform.databases.template' => 'sqlite',
            'platform.databases.sqlite_path' => $this->dir,
            'database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true],
            'filesystems.disks.local.root' => $this->dir.'/files',
        ]);
        Artisan::call('migrate', ['--database' => 'central', '--path' => 'database/migrations/central', '--force' => true]);
        Plan::seedDefaults();
    }

    protected function tearDownTenancy(): void
    {
        app(Tenancy::class)->end();
        foreach (array_keys(DB::getConnections()) as $c) {
            DB::purge($c);
        }
        File::deleteDirectory($this->dir);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenancy();
    }

    protected function tearDown(): void
    {
        $this->tearDownTenancy();
        parent::tearDown();
    }

    protected function agency(string $slug, string $name, string $plan = 'starter'): Tenant
    {
        return app(Provisioner::class)->provision(['slug' => $slug, 'name' => $name, 'email' => 'boss@'.$slug.'.test', 'admin_name' => $name.' Boss', 'plan' => $plan]);
    }

    /** A bearer token for the agency's first admin. */
    protected function adminToken(Tenant $tenant): string
    {
        return app(Tenancy::class)->run($tenant, fn () => User::where('email', $tenant->email)->first()->createToken('test')->plainTextToken);
    }

    protected function as(Tenant $tenant, string $token, string $method, string $path, array $data = [], array $headers = [])
    {
        return $this->json($method, 'http://'.$tenant->slug.'.crm.test/api/v1/'.ltrim($path, '/'), $data, ['Authorization' => 'Bearer '.$token] + $headers);
    }
}
