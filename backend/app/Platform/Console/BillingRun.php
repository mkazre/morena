<?php

namespace App\Platform\Console;

use App\Platform\Billing\Billing;
use App\Platform\Models\Tenant;
use Illuminate\Console\Command;
use Throwable;

/** Daily: trial reminders, renewals charged to saved cards, retries, and pausing/locking overdue accounts. */
class BillingRun extends Command
{
    protected $signature = 'billing:run {--tenant=* : Only these workspace slugs}';

    protected $description = 'Run subscription billing for every agency';

    public function handle(Billing $billing): int
    {
        $only = (array) $this->option('tenant');
        $q = Tenant::whereIn('status', ['trialing', 'active', 'past_due', 'suspended', 'locked'])->whereNotNull('provisioned_at')
            ->when($only, fn ($q) => $q->whereIn('slug', $only));
        foreach ($q->cursor() as $t) {
            try {
                $before = $t->status;
                $billing->run($t);
                $t->refresh();
                $this->line(sprintf('%-24s %s%s', $t->slug, $before, $before !== $t->status ? ' → '.$t->status : ''));
            } catch (Throwable $e) {
                report($e);
                $this->error('ERR '.$t->slug.': '.$e->getMessage());
            }
        }

        return self::SUCCESS;
    }
}
