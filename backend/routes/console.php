<?php

use Illuminate\Support\Facades\Schedule;

/*
| Scheduled jobs. On cPanel add ONE cron job (every minute):
|   cd /home/CPANELUSER/morena-crm && /opt/cpanel/ea-php83/root/usr/bin/php artisan schedule:run >> /dev/null 2>&1
| Times are in the app timezone (Africa/Johannesburg).
*/
Schedule::command('morena:daily')->dailyAt('06:00')->withoutOverlapping();
Schedule::command('morena:weekly-digest')->weeklyOn(1, '07:00')->withoutOverlapping();
Schedule::command('morena:send-mailings')->everyMinute()->withoutOverlapping(10);
Schedule::command('insights:daily')->dailyAt('02:30')->withoutOverlapping(60);

// Mackenzie Bonds: applications started on the portal but never submitted (no account) are removed after 14 days,
// with their uploaded files (POPIA — no reason to keep them).
Artisan::command('bonds:tidy', function () {
    $old = \App\Models\Application::whereNull('user_id')->where('status', 'draft')->where('updated_at', '<', now()->subDays(14))->get();
    $old->each(fn ($a) => \App\Http\Controllers\Portal\PortalController::purge($a));
    $this->info('Removed '.$old->count().' abandoned draft(s).');
})->purpose('Delete portal drafts nobody submitted within 14 days');
Schedule::command('bonds:tidy')->dailyAt('03:15')->withoutOverlapping();
// Mackenzie Bonds: tell consultants (and admins, for unassigned work) about newly overdue work, once per item.
Artisan::command('bonds:sla', fn () => $this->info('Alerts: '.app(\App\Services\Bonds\Workload::class)->alert()))->purpose('Notify overdue work (service levels)');
Schedule::command('bonds:sla')->hourlyAt(5)->withoutOverlapping();
