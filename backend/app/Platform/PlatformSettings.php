<?php

namespace App\Platform;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Settings the owner changes in the console (Settings). Stored in the central database and laid over the config that
 * comes from .env; a setting that was never saved, or was cleared, keeps its .env value. Secrets stay in .env only.
 */
class PlatformSettings
{
    /** key => [config path, label, type, group, hint] — type: text, email, number, bool, days (list of numbers) */
    public const FIELDS = [
        'product_name' => ['platform.product_name', 'Product name', 'text', 'brand', 'Used in emails, invoices and the apps.'],
        'support_email' => ['platform.support.email', 'Support email', 'email', 'brand', 'Shown to agencies and on the website.'],
        'support_phone' => ['platform.support.phone', 'Support phone', 'text', 'brand', null],
        'support_whatsapp' => ['platform.support.whatsapp', 'WhatsApp number', 'text', 'brand', 'With country code, e.g. 27821234567. Used by "Chat to us on WhatsApp" on the website.'],
        'careers_email' => ['platform.support.careers', 'Careers email', 'email', 'brand', 'Told about new job applications. Empty = the support email.'],
        'signups_open' => ['platform.signups_open', 'Accept new sign-ups from the website', 'bool', 'signup', 'Switch off to pause sign-ups; existing agencies are not affected.'],
        'trial_days' => ['platform.trial_days', 'Free trial (days)', 'number', 'signup', 'For packages that don’t set their own.'],
        'legal_name' => ['platform.billing.legal_name', 'Legal name', 'text', 'invoice', 'On every tax invoice.'],
        'vat_number' => ['platform.billing.vat_number', 'VAT number', 'text', 'invoice', null],
        'address' => ['platform.billing.address', 'Address', 'text', 'invoice', null],
        'billing_email' => ['platform.billing.email', 'Billing email', 'email', 'invoice', 'Receives website enquiries too.'],
        'trial_reminder_days' => ['platform.billing.trial_reminder_days', 'Remind before the trial ends (days)', 'days', 'dunning', 'e.g. 4, 1'],
        'retry_days' => ['platform.billing.retry_days', 'Retry the card after (days)', 'days', 'dunning', 'e.g. 1, 3, 5'],
        'suspend_after_days' => ['platform.billing.suspend_after_days', 'Read-only after (days)', 'number', 'dunning', null],
        'lock_after_days' => ['platform.billing.lock_after_days', 'Locked after (days)', 'number', 'dunning', null],
        'cancel_after_days' => ['platform.billing.cancel_after_days', 'Cancelled after (days)', 'number', 'dunning', null],
    ];

    /** Config values as .env gives them, remembered the first time anything is overridden. */
    private static array $defaults = [];

    public static function apply(): void
    {
        if (! Tenancy::enabled()) {
            return;
        }
        try {
            $rows = DB::connection('central')->table('platform_settings')->pluck('value', 'key');
        } catch (Throwable) {
            return; // not migrated yet
        }
        foreach (self::FIELDS as $key => [$path]) {
            self::$defaults[$path] ??= config($path);
            $v = isset($rows[$key]) ? json_decode((string) $rows[$key], true) : null;
            config([$path => $v ?? self::$defaults[$path]]);
        }
    }

    public static function all(): array
    {
        return collect(self::FIELDS)->map(fn ($f, $key) => ['key' => $key, 'label' => $f[1], 'type' => $f[2], 'group' => $f[3], 'hint' => $f[4], 'value' => config($f[0])])->values()->all();
    }

    public static function save(array $values): void
    {
        foreach (array_intersect_key($values, self::FIELDS) as $key => $v) {
            $v = is_string($v) && trim($v) === '' ? null : $v;
            $table = DB::connection('central')->table('platform_settings');
            $v === null
                ? $table->where('key', $key)->delete()
                : $table->updateOrInsert(['key' => $key], ['value' => json_encode($v), 'updated_at' => now(), 'created_at' => now()]);
        }
        self::apply();
    }
}
