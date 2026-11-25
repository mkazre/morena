<?php

namespace App\Platform\Console;

use App\Platform\Models\PlatformUser;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/** First console user (and more later from the console). The password is printed once; 2FA is set up at first sign-in. */
class PlatformUserCreate extends Command
{
    protected $signature = 'platform:user {email} {name} {--role=owner : owner, support, finance, sales or website}';

    protected $description = 'Create a platform console user';

    public function handle(): int
    {
        if (! in_array($this->option('role'), PlatformUser::ROLES, true)) {
            $this->error('Role must be one of: '.implode(', ', PlatformUser::ROLES));

            return self::FAILURE;
        }
        $password = Str::password(16, symbols: false);
        PlatformUser::updateOrCreate(['email' => strtolower($this->argument('email'))], ['name' => $this->argument('name'), 'role' => $this->option('role'),
            'password' => $password, 'two_factor_secret' => null, 'two_factor_confirmed_at' => null]);
        $this->info('OK  '.$this->argument('email').' — temporary password: '.$password);
        $this->line('    Sign in at https://'.config('platform.central_domain').'/console/ and set up two-factor; then change the password.');

        return self::SUCCESS;
    }
}
