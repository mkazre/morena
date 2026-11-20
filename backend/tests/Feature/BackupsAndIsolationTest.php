<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Platform\Backups;
use App\Platform\Tenancy;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\WithTenancy;
use Tests\TestCase;

/** Launch checks: backups restore, and an agency's cache and queued jobs never cross into another agency. */
class BackupsAndIsolationTest extends TestCase
{
    use WithTenancy;

    public function test_backups_restore_and_are_pruned(): void
    {
        config(['filesystems.disks.backups' => ['driver' => 'local', 'root' => $this->dir.'/backups', 'throw' => true]]);
        $acme = $this->agency('acme', 'Acme Homes');
        app(Tenancy::class)->run($acme, function () {
            Lead::create(['name' => "O'Brien \"Quotes\" ñ", 'source' => 'website', 'interest_description' => "Line 1\nLine 2"]);
            Lead::create(['name' => 'Second', 'source' => 'referral']);
        });

        $this->assertSame(0, Artisan::call('tenants:backup'));
        [$path] = [collect(Storage::disk('backups')->allFiles())->first()];
        $this->assertStringStartsWith('tenants/'.strtolower($acme->id).'/backups/', $path);

        // Restore into an empty database and compare.
        $sql = gzdecode(Storage::disk('backups')->get($path));
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec($sql);
        $this->assertSame(2, (int) $pdo->query('select count(*) from leads')->fetchColumn());
        $this->assertSame("O'Brien \"Quotes\" ñ", $pdo->query("select name from leads where source = 'website'")->fetchColumn());
        $this->assertSame("Line 1\nLine 2", $pdo->query("select interest_description from leads where source = 'website'")->fetchColumn());
        $this->assertGreaterThan(0, (int) $pdo->query('select count(*) from users')->fetchColumn());

        // Pruning keeps recent backups and always the newest.
        Storage::disk('backups')->put('tenants/'.strtolower($acme->id).'/backups/2020-01-01-000000.sql.gz', 'old');
        $this->assertSame(1, app(Backups::class)->prune($acme, 30));
        $this->assertCount(1, Storage::disk('backups')->allFiles());
    }

    public function test_cache_and_queued_jobs_stay_in_their_agency(): void
    {
        $acme = $this->agency('acme', 'Acme Homes');
        $beta = $this->agency('beta', 'Beta Realty');
        $tenancy = app(Tenancy::class);
        config(['cache.default' => 'database']);

        $tenancy->run($acme, fn () => Cache::put('dashboard', 'acme numbers', 60));
        $this->assertNull($tenancy->run($beta, fn () => Cache::get('dashboard')));
        $this->assertSame('acme numbers', $tenancy->run($acme, fn () => Cache::get('dashboard')));

        // A job queued inside an agency carries that agency, so the worker runs it there.
        config(['queue.connections.database.connection' => 'central']);
        $tenancy->run($beta, function () {
            dispatch(fn () => null)->onConnection('database'); // queued when the statement ends, still inside Beta
        });
        $payload = json_decode(\Illuminate\Support\Facades\DB::connection('central')->table('jobs')->value('payload'), true);
        $this->assertSame($beta->id, $payload['tenant_id']);
    }
}
