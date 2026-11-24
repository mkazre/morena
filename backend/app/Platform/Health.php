<?php

namespace App\Platform;

use App\Platform\Billing\PayFast;
use App\Platform\Models\Plan;
use App\Platform\Models\PlatformUser;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/** Is the platform set up and running properly? Used by `php artisan platform:doctor` and the console's System page. */
class Health
{
    /** @var array<int,array{level:string,group:string,message:string}> */
    private array $out = [];

    private function add(string $level, string $group, string $message): void
    {
        $this->out[] = compact('level', 'group', 'message');
    }

    private function check(string $group, bool $good, string $ok, string $bad, bool $fatal = true): void
    {
        $this->add($good ? 'ok' : ($fatal ? 'fail' : 'warn'), $group, $good ? $ok : $bad);
    }

    /** Minutes since the every-minute cron last ran, or null if never. */
    public static function heartbeatMinutes(): ?int
    {
        $beat = rescue(fn () => Cache::store('database')->get('platform:heartbeat'), null, false);

        return $beat ? (int) abs(now()->diffInMinutes(Carbon::parse($beat))) : null;
    }

    /** @return array<int,array{level:string,group:string,message:string}> level: ok, warn, fail */
    public function checks(): array
    {
        $this->out = [];
        $domain = (string) config('platform.central_domain');
        $prod = app()->isProduction();

        $this->check('Platform', Tenancy::enabled(), 'Platform mode is on', 'PLATFORM_ENABLED is not true');
        $this->check('Platform', (bool) config('app.key'), 'APP_KEY is set', 'APP_KEY is missing — run php artisan key:generate');
        $this->check('Platform', ! config('app.debug') || ! $prod, 'APP_DEBUG is off', 'APP_DEBUG is on in production — set APP_DEBUG=false');
        $this->check('Platform', str_contains($domain, '.') && ! str_ends_with($domain, '.test'), 'Central domain: '.$domain, 'CENTRAL_DOMAIN looks like a test value: '.$domain);
        $this->check('Platform', config('platform.url_scheme') === 'https' && ! config('platform.url_port'), 'Links use https', 'PLATFORM_URL_SCHEME/PORT are set for local testing', false);
        $this->check('Platform', empty(config('session.domain')), 'Session cookies stay on each subdomain', 'SESSION_DOMAIN is set — clear it so agencies never share a cookie');
        $this->check('Platform', config('queue.connections.database.connection') === 'central' || config('queue.default') !== 'database', 'Queue uses the central database',
            'Set DB_QUEUE_CONNECTION=central so queued jobs aren’t lost inside an agency database');

        // Wildcard DNS: a random subdomain must point at this server.
        $probe = Str::lower(Str::random(10)).'.'.$domain;
        $ip = gethostbyname($probe);
        $this->check('Domain', $ip !== $probe, 'Wildcard DNS: '.$probe.' → '.$ip, 'Wildcard DNS is not set: *.'.$domain.' must point to this server');

        try {
            DB::connection('central')->getPdo();
            $this->add('ok', 'Databases', 'Central database reachable ('.config('database.connections.central.database').')');
            $this->check('Databases', Plan::where('is_public', true)->exists(), 'Packages exist ('.Plan::count().')', 'No packages — run php artisan plans:seed');
            $this->check('Security', PlatformUser::whereNotNull('two_factor_confirmed_at')->exists(), 'A console user with two-factor exists', 'No console user with two-factor yet — php artisan platform:user you@… "Your Name"', false);
        } catch (Throwable $e) {
            $this->add('fail', 'Databases', 'Central database: '.$e->getMessage());
        }

        $driver = config('platform.databases.driver');
        try {
            Tenancy::creator()->exists('platform_doctor_probe');
            $this->add('ok', 'Databases', 'Agency databases can be managed ('.$driver.($driver === 'cpanel' ? ', '.Database\CpanelUapiCreator::mode() : '').')');
        } catch (Throwable $e) {
            $this->add('fail', 'Databases', 'Agency database creator ('.$driver.'): '.$e->getMessage());
        }
        $this->check('Databases', $driver !== 'sqlite' || ! $prod, 'Agency database driver: '.$driver, 'TENANT_DB_DRIVER=sqlite is for local testing only');

        $this->check('Payments', app(PayFast::class)->configured() && (bool) config('platform.payfast.passphrase'), 'PayFast merchant details set', 'PayFast merchant id / key / passphrase missing');
        $this->check('Payments', ! config('platform.payfast.sandbox') || ! $prod, 'PayFast is live', 'PayFast is in SANDBOX mode — set PAYFAST_SANDBOX=false to take real payments', false);
        $this->check('Payments', (bool) config('platform.billing.vat_number'), 'VAT number on invoices', 'PLATFORM_VAT_NUMBER not set (needed on tax invoices once VAT-registered)', false);

        foreach (['default files' => config('filesystems.default'), 'backups' => 'backups'] as $label => $disk) {
            try {
                $p = 'doctor/'.Str::random(8).'.txt';
                Storage::disk($disk)->put($p, 'ok');
                Storage::disk($disk)->delete($p);
                $this->add('ok', 'Storage', 'Storage works: '.$label.' ('.$disk.', '.config("filesystems.disks.$disk.driver").')');
            } catch (Throwable $e) {
                $this->add('fail', 'Storage', 'Storage '.$label.': '.$e->getMessage());
            }
        }
        $this->check('Storage', config('filesystems.disks.backups.driver') !== 'local' || ! $prod, 'Backups go off the server', 'Backups are on the same server — set BACKUP_DRIVER=bunny with its own zone', false);
        $this->check('Email', ! in_array(config('mail.default'), ['log', 'array'], true), 'Mail is sent ('.config('mail.default').')', 'MAIL_MAILER='.config('mail.default').' — emails are not really sent');

        $min = self::heartbeatMinutes();
        $this->check('Scheduler', $min !== null && $min < 15, 'Scheduler is running (last beat '.$min.' min ago)', 'The every-minute cron (schedule:run) has not run in the last 15 minutes', false);
        $failed = rescue(fn () => DB::connection('central')->table('failed_jobs')->count(), 0, false);
        $this->check('Scheduler', $failed === 0, 'No failed background jobs', $failed.' background job'.($failed === 1 ? ' has' : 's have').' failed — see System → Jobs', false);

        return $this->out;
    }
}
