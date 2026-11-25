<?php

use Illuminate\Support\Facades\Schedule;

/*
| Scheduled jobs. On cPanel add ONE cron job (every minute):
|   cd /home/CPANELUSER/morena-crm && /opt/cpanel/ea-php83/root/usr/bin/php artisan schedule:run >> /dev/null 2>&1
| Times are in the app timezone (Africa/Johannesburg).
*/
// SaaS (PLATFORM_ENABLED): each job runs once per agency, inside that agency's database.
$each = fn (string $command) => config('platform.enabled') ? 'tenants:run "'.$command.'"' : $command;

Schedule::command($each('morena:daily'))->dailyAt('06:00')->withoutOverlapping();
Schedule::command($each('morena:weekly-digest'))->weeklyOn(1, '07:00')->withoutOverlapping();
Schedule::command($each('morena:send-mailings'))->everyMinute()->withoutOverlapping(10);
Schedule::command($each('insights:daily'))->dailyAt('02:30')->withoutOverlapping(60);
if (config('platform.enabled')) {
    // Shared queue on the central database; no always-on worker on cPanel.
    Schedule::command('queue:work --stop-when-empty --max-time=50')->everyMinute()->withoutOverlapping(2);
    Schedule::command('tenants:usage')->dailyAt('01:30')->withoutOverlapping(120);
    Schedule::command('billing:run')->dailyAt('08:00')->withoutOverlapping(60);
    Schedule::command('site:tidy')->dailyAt('04:30');
    Schedule::command('tenants:backup')->dailyAt('03:00')->withoutOverlapping(240);
    Schedule::call(fn () => \Illuminate\Support\Facades\Cache::store('database')->put('platform:heartbeat', now()->toIso8601String(), 86400))->name('platform:heartbeat')->everyFiveMinutes();
    // Sign-ups are set up straight after the website answers; finish any that were interrupted.
    Schedule::call(function () {
        \App\Platform\Models\Tenant::where('status', 'provisioning')->where('created_at', '<', now()->subMinutes(3))->get()
            ->each(fn ($t) => rescue(fn () => app(\App\Platform\Provisioner::class)->resume($t)));
    })->name('platform:resume-signups')->everyFiveMinutes()->withoutOverlapping(30);
}
