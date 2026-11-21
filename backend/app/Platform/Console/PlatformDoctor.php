<?php

namespace App\Platform\Console;

use App\Platform\Billing\PayFast;
use App\Platform\Models\Plan;
use App\Platform\Models\PlatformUser;
use App\Platform\Tenancy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Go-live checklist for the platform server: php artisan platform:doctor
 * (run it from a temporary cron on cPanel, like the deploy). Nothing is changed.
 */
class PlatformDoctor extends Command
{
    protected $signature = 'platform:doctor';

    protected $description = 'Check the SaaS platform set-up (domain, databases, payments, storage, mail, cron)';

    private int $fails = 0;

    private int $warns = 0;

    private function good(string $m): void
    {
        $this->line('<info>OK  </info> '.$m);
    }

    private function warn_(string $m): void
    {
        $this->warns++;
        $this->line('<comment>WARN</comment> '.$m);
    }

    private function bad(string $m): void
    {
        $this->fails++;
        $this->line('<error>FAIL</error> '.$m);
    }

    private function check(bool $good, string $okMsg, string $badMsg, bool $fatal = true): void
    {
        $good ? $this->good($okMsg) : ($fatal ? $this->bad($badMsg) : $this->warn_($badMsg));
    }

    public function handle(): int
    {
        $domain = (string) config('platform.central_domain');
        $this->line('== Platform doctor — '.$domain.' ('.app()->environment().') ==');

        $this->check(Tenancy::enabled(), 'Platform mode is on', 'PLATFORM_ENABLED is not true');
        $this->check((bool) config('app.key'), 'APP_KEY is set', 'APP_KEY is missing — run php artisan key:generate');
        $this->check(! config('app.debug') || ! app()->isProduction(), 'APP_DEBUG is off', 'APP_DEBUG is on in production — set APP_DEBUG=false');
        $this->check(str_contains($domain, '.') && ! str_ends_with($domain, '.test'), 'Central domain: '.$domain, 'CENTRAL_DOMAIN looks like a test value: '.$domain);
        $this->check(config('platform.url_scheme') === 'https' && ! config('platform.url_port'), 'Links use https', 'PLATFORM_URL_SCHEME/PORT are set for local testing', false);
        $this->check(empty(config('session.domain')), 'Session cookies stay on each subdomain', 'SESSION_DOMAIN is set — clear it so agencies never share a cookie');
        $this->check(config('queue.connections.database.connection') === 'central' || config('queue.default') !== 'database', 'Queue uses the central database',
            'Set DB_QUEUE_CONNECTION=central so queued jobs aren’t lost inside an agency database');

        // Wildcard DNS: a random subdomain must point at this server.
        $probe = Str::lower(Str::random(10)).'.'.$domain;
        $ip = gethostbyname($probe);
        $this->check($ip !== $probe, 'Wildcard DNS: '.$probe.' → '.$ip, 'Wildcard DNS is not set: *.'.$domain.' must point to this server');

        try {
            DB::connection('central')->getPdo();
            $this->good('Central database reachable ('.config('database.connections.central.database').')');
            $this->check(Plan::where('is_public', true)->exists(), 'Packages exist ('.Plan::count().')', 'No packages — run php artisan plans:seed');
            $this->check(PlatformUser::whereNotNull('two_factor_confirmed_at')->exists(), 'A console user with two-factor exists', 'No console user with two-factor yet — php artisan platform:user you@… "Your Name"', false);
        } catch (Throwable $e) {
            $this->bad('Central database: '.$e->getMessage());
        }

        $driver = config('platform.databases.driver');
        try {
            Tenancy::creator()->exists('platform_doctor_probe');
            $this->good('Agency databases can be managed ('.$driver.($driver === 'cpanel' ? ', '.\App\Platform\Database\CpanelUapiCreator::mode() : '').')');
        } catch (Throwable $e) {
            $this->bad('Agency database creator ('.$driver.'): '.$e->getMessage());
        }
        $this->check($driver !== 'sqlite' || ! app()->isProduction(), 'Agency database driver: '.$driver, 'TENANT_DB_DRIVER=sqlite is for local testing only');

        $pf = app(PayFast::class);
        $this->check($pf->configured() && (bool) config('platform.payfast.passphrase'), 'PayFast merchant details set', 'PayFast merchant id / key / passphrase missing');
        $this->check(! config('platform.payfast.sandbox') || ! app()->isProduction(), 'PayFast is live', 'PayFast is in SANDBOX mode — set PAYFAST_SANDBOX=false to take real payments', false);
        $this->check((bool) config('platform.billing.vat_number'), 'VAT number on invoices', 'PLATFORM_VAT_NUMBER not set (needed on tax invoices once VAT-registered)', false);

        foreach (['default files' => config('filesystems.default'), 'backups' => 'backups'] as $label => $disk) {
            try {
                $p = 'doctor/'.Str::random(8).'.txt';
                Storage::disk($disk)->put($p, 'ok');
                Storage::disk($disk)->delete($p);
                $this->good('Storage works: '.$label.' ('.$disk.', '.config("filesystems.disks.$disk.driver").')');
            } catch (Throwable $e) {
                $this->bad('Storage '.$label.': '.$e->getMessage());
            }
        }
        $this->check(config('filesystems.disks.backups.driver') !== 'local' || ! app()->isProduction(), 'Backups go off the server', 'Backups are on the same server — set BACKUP_DRIVER=bunny with its own zone', false);
        $this->check(! in_array(config('mail.default'), ['log', 'array'], true), 'Mail is sent ('.config('mail.default').')', 'MAIL_MAILER='.config('mail.default').' — emails are not really sent');

        $beat = Cache::store('database')->get('platform:heartbeat');
        $this->check($beat && now()->diffInMinutes($beat) < 15, 'Scheduler is running (last beat '.$beat.')', 'The every-minute cron (schedule:run) has not run in the last 15 minutes', false);

        $this->line('');
        $this->line($this->fails ? "<error> {$this->fails} problem(s) to fix </error>, {$this->warns} warning(s)" : "<info> Ready </info> — {$this->warns} warning(s)");

        return $this->fails ? self::FAILURE : self::SUCCESS;
    }
}
