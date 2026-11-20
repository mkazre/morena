<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Setting;
use App\Models\User;
use App\Platform\Models\Tenant;
use App\Platform\Provisioner;
use App\Platform\Tenancy;
use App\Support\BunnyStorageAdapter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tests\TestCase;

/** SaaS: each agency gets its own database and file folder, and nothing reaches across. */
class TenancyTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/crm-tenancy-'.uniqid(); // outside OneDrive: much faster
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
    }

    protected function tearDown(): void
    {
        app(Tenancy::class)->end();
        foreach (array_keys(DB::getConnections()) as $c) {
            DB::purge($c);
        }
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function agency(string $slug, string $name): Tenant
    {
        return app(Provisioner::class)->provision(['slug' => $slug, 'name' => $name, 'email' => 'boss@'.$slug.'.test', 'admin_name' => $name.' Boss']);
    }

    public function test_workspaces_are_provisioned_and_isolated(): void
    {
        $acme = $this->agency('acme', 'Acme Homes');
        $beta = $this->agency('beta-realty', 'Beta Realty');
        $tenancy = app(Tenancy::class);

        $this->assertSame('trialing', $acme->status);
        $this->assertNotNull($acme->trial_ends_at);
        $this->assertSame('t_beta_realty', $beta->database);
        $this->assertFileExists($this->dir.'/t_acme.sqlite');
        $this->assertTrue($acme->events()->where('type', 'ready')->exists());

        // Each database has its own admin, company name and reference data.
        $tokenA = $tenancy->run($acme, function () {
            $this->assertSame('Acme Homes', Setting::current()->company_name);
            $this->assertTrue(User::where('email', 'boss@acme.test')->first()->hasRole('admin'));
            $this->assertSame(1, User::count());
            Lead::create(['name' => 'Only in Acme', 'source' => 'website']);

            return User::first()->createToken('test')->plainTextToken;
        });
        $tenancy->run($beta, function () {
            $this->assertSame('Beta Realty', Setting::current()->company_name);
            $this->assertSame(0, Lead::count());
            $this->assertNull(User::where('email', 'boss@acme.test')->first());
        });
        $this->assertFalse($tenancy->active());

        // The subdomain picks the agency; a token from one agency means nothing in another.
        $this->getJson('http://acme.crm.test/api/v1/auth/me', ['Authorization' => 'Bearer '.$tokenA])->assertOk()->assertJsonPath('user.email', 'boss@acme.test');
        $this->getJson('http://beta-realty.crm.test/api/v1/auth/me', ['Authorization' => 'Bearer '.$tokenA])->assertUnauthorized();

        // Unknown workspace, the central site, a workspace still being set up, and a closed one.
        $this->getJson('http://nobody.crm.test/api/v1/auth/me')->assertNotFound();
        $this->getJson('http://crm.test/api/v1/auth/me')->assertNotFound();
        $this->get('http://www.crm.test/up')->assertOk();
        $this->get('http://evil.example.com/api/v1/auth/me')->assertNotFound();
        $beta->update(['status' => 'provisioning']);
        $this->getJson('http://beta-realty.crm.test/api/v1/auth/me')->assertStatus(503);
        $beta->update(['status' => 'cancelled']);
        $this->get('http://beta-realty.crm.test/api/v1/auth/me')->assertForbidden()->assertSee('not available');
    }

    public function test_files_are_kept_in_each_agencys_own_folder(): void
    {
        $acme = $this->agency('acme', 'Acme Homes');
        $beta = $this->agency('beta', 'Beta');
        $tenancy = app(Tenancy::class);

        $tenancy->run($acme, fn () => Storage::put('documents/secret.pdf', 'acme'));
        $this->assertFileExists($this->dir.'/files/tenants/'.strtolower($acme->id).'/documents/secret.pdf');
        $this->assertFalse($tenancy->run($beta, fn () => Storage::exists('documents/secret.pdf')));
        $this->assertFalse(Storage::exists('documents/secret.pdf')); // back outside any agency

        $bunny = new BunnyStorageAdapter('zone', 'key', 'jh', null, 'tenants/abc');
        $this->assertSame('https://jh.storage.bunnycdn.com/zone/tenants/abc/', $bunny->baseUrl());
    }

    public function test_workspace_addresses_are_checked_and_commands_run_per_agency(): void
    {
        $this->agency('acme', 'Acme Homes');
        $this->assertSame('That address is reserved.', Tenant::slugProblem('www'));
        $this->assertSame('That address is taken.', Tenant::slugProblem('acme'));
        $this->assertNotNull(Tenant::slugProblem('Bad_Name'));
        $this->assertNotNull(Tenant::slugProblem('-acme'));
        $this->assertNull(Tenant::slugProblem('new-agency'));
        $this->expectException(InvalidArgumentException::class);
        try {
            $this->assertSame(0, Artisan::call('tenants:run', ['line' => 'about --only=environment']));
            $this->assertStringContainsString('OK  acme', Artisan::output());
            $this->assertSame(0, Artisan::call('tenants:migrate'));
        } finally {
            $this->agency('www', 'Nope');
        }
    }
}
