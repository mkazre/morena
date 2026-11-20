<?php

namespace App\Platform\Console;

use App\Platform\Models\Tenant;
use App\Platform\Provisioner;
use Illuminate\Console\Command;
use Throwable;

class TenantsCreate extends Command
{
    protected $signature = 'tenants:create {slug : Workspace address, e.g. acme → acme.CENTRAL_DOMAIN} {name : Agency name}
        {--email= : First admin (gets a set-password email)} {--admin-name=} {--ppra=} {--province=}
        {--resume : Finish a workspace whose set-up failed}';

    protected $description = 'Create an agency workspace: database, tables, reference data and first admin';

    public function handle(Provisioner $provisioner): int
    {
        $progress = fn ($key, $label) => $this->line('  … '.$label);
        try {
            if ($this->option('resume')) {
                $tenant = Tenant::where('slug', $this->argument('slug'))->firstOrFail();
                $tenant = $provisioner->resume($tenant, $progress);
            } else {
                $tenant = $provisioner->provision(['slug' => $this->argument('slug'), 'name' => $this->argument('name'), 'email' => $this->option('email'),
                    'admin_name' => $this->option('admin-name'), 'ppra_number' => $this->option('ppra'), 'province' => $this->option('province')], $progress);
            }
        } catch (Throwable $e) {
            $this->error('FAILED: '.$e->getMessage());

            return self::FAILURE;
        }
        $this->info('OK  '.$tenant->name.' is ready at '.$tenant->url());

        return self::SUCCESS;
    }
}
