<?php

namespace Tests\Feature;

use App\Platform\Database\CpanelUapiCreator;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/** Agency databases on cPanel: by API token, by the cPanel password, or by the server's own uapi program. */
class CpanelCreatorTest extends TestCase
{
    private function base(array $over): void
    {
        config(['platform.cpanel' => $over + ['host' => 'https://cp.test:2083', 'user' => 'acct', 'token' => null, 'password' => null, 'auth' => null, 'uapi_bin' => '/usr/bin/uapi'],
            'platform.databases.username' => 'acct_crm']);
    }

    public function test_password_and_token_modes(): void
    {
        Http::fake(['cp.test:2083/execute/Mysql/list_databases*' => Http::response(['status' => 1, 'data' => []]), 'cp.test:2083/*' => Http::response(['status' => 1, 'data' => null])]);
        $this->base(['password' => 'secret']);
        $this->assertSame('password', CpanelUapiCreator::mode());
        (new CpanelUapiCreator)->create('acct_t_acme');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'create_database?name=acct_t_acme') && $r->hasHeader('Authorization', 'Basic '.base64_encode('acct:secret')));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'set_privileges_on_database') && $r['user'] === 'acct_crm');

        $this->base(['token' => 'TOK', 'password' => 'secret']);
        $this->assertSame('token', CpanelUapiCreator::mode()); // token wins when both are set
    }

    public function test_server_uapi_program_mode_and_errors(): void
    {
        $this->base(['auth' => 'cli']);
        Process::fake(['*list_databases*' => Process::result(json_encode(['result' => ['status' => 1, 'data' => [['database' => 'acct_t_old']]]])),
            '*create_database*' => Process::result(json_encode(['result' => ['status' => 1]])),
            '*set_privileges_on_database*' => Process::result(json_encode(['result' => ['status' => 0, 'errors' => ['No such user']]]))]);
        $c = new CpanelUapiCreator;
        $this->assertTrue($c->exists('acct_t_old'));
        try {
            $c->create('acct_t_new');
            $this->fail('should report the cPanel error');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('No such user', $e->getMessage());
        }
        Process::assertRan(fn ($p) => in_array('name=acct_t_new', (array) $p->command, true) && in_array('/usr/bin/uapi', (array) $p->command, true));

        $this->base([]);
        $this->expectExceptionMessage('cPanel API is not set up');
        (new CpanelUapiCreator)->exists('x');
    }
}
