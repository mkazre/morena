<?php

namespace App\Platform\Console;

use App\Platform\Site\Application;
use Illuminate\Console\Command;

/** POPIA: job applications (and their CVs) are not kept longer than we told the applicant. */
class SiteTidy extends Command
{
    protected $signature = 'site:tidy';

    protected $description = 'Delete job applications older than '.Application::KEEP_MONTHS.' months (not people who were hired)';

    public function handle(): int
    {
        $old = Application::where('stage', '!=', 'hired')->where('updated_at', '<', now()->subMonths(Application::KEEP_MONTHS))->get();
        $old->each->delete();
        $this->info($old->count().' old job applications deleted.');

        return self::SUCCESS;
    }
}
