<?php

namespace App\Platform\Console;

use App\Platform\Health;
use App\Platform\PlatformSettings;
use Illuminate\Console\Command;

/**
 * Go-live checklist for the platform server: php artisan platform:doctor
 * (run it from a temporary cron on cPanel, like the deploy). Nothing is changed.
 */
class PlatformDoctor extends Command
{
    protected $signature = 'platform:doctor';

    protected $description = 'Check the SaaS platform set-up (domain, databases, payments, storage, mail, cron)';

    public function handle(Health $health): int
    {
        $this->line('== Platform doctor — '.config('platform.central_domain').' ('.app()->environment().') ==');
        PlatformSettings::apply();
        $n = ['ok' => 0, 'warn' => 0, 'fail' => 0];
        foreach ($health->checks() as $c) {
            $n[$c['level']]++;
            $this->line(match ($c['level']) { 'ok' => '<info>OK  </info> ', 'warn' => '<comment>WARN</comment> ', default => '<error>FAIL</error> ' }.$c['message']);
        }
        $this->line('');
        $this->line($n['fail'] ? "<error> {$n['fail']} problem(s) to fix </error>, {$n['warn']} warning(s)" : "<info> Ready </info> — {$n['warn']} warning(s)");

        return $n['fail'] ? self::FAILURE : self::SUCCESS;
    }
}
