<?php

namespace Database\Seeders;

use App\Models\Bank;
use App\Models\ClientType;
use App\Models\CommissionSetting;
use App\Models\PipelineStage;
use App\Models\Service;
use App\Models\Setting;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Mackenzie Bonds defaults: company details, client types, banks, services with their intake forms and documents,
 * and the client-facing names of the pipeline stages. Installs each part only when it is missing, so it is safe to
 * run on every deploy and never overwrites what has been changed in admin.
 */
class MackenzieSeeder extends Seeder
{
    public function run(): void
    {
        self::install();
    }

    public static function content(): array
    {
        return require database_path('content/mackenzie-services.php');
    }

    public static function install(): void
    {
        if (! Schema::hasTable('services')) {
            return;
        }
        $c = self::content();

        $s = Setting::current();
        $fill = [];
        foreach ($c['settings'] as $k => $v) {
            $now = $s->getAttribute($k);
            if ($now === null || $now === '' || ($k === 'company_name' && $now === 'Morena Properties')) {
                $fill[$k] = $v;
            }
        }
        if ($fill) {
            $s->forceFill($fill)->save();
        }

        // A bond originator earns a fee from the bank on registration (a percentage of the bond), not 6% of a sale.
        $cs = CommissionSetting::current();
        if ((float) $cs->base_rate_percent === 6.0) {
            $cs->update(['base_rate_percent' => 0.5]);
        }

        if (! ClientType::exists()) {
            foreach ($c['client_types'] as $i => [$key, $name, $desc, $icon, $business, $partner]) {
                ClientType::create(['key' => $key, 'name' => $name, 'description' => $desc, 'icon' => $icon, 'is_business' => $business, 'is_partner' => $partner, 'position' => $i]);
            }
        }

        if (! Bank::exists()) {
            foreach ($c['banks'] as $i => [$name, $color]) {
                Bank::create(['name' => $name, 'color' => $color, 'position' => $i]);
            }
        }

        if (! Service::exists()) {
            foreach ($c['services'] as $i => $sv) {
                $service = Service::create(collect($sv)->except(['fields', 'documents'])->all() + ['position' => $i]);
                self::addFields($service, $sv['fields']);
                self::addDocuments($service, $sv['documents']);
            }
        }

        self::stageLabels();
    }

    public static function addFields(Service $service, array $fields): void
    {
        $seen = [];
        foreach (array_values($fields) as $i => [$key, $label, $type, $options, $required, $extra]) {
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $service->fields()->create(['key' => $key, 'label' => $label, 'type' => $type, 'options' => $options ? array_values($options) : null,
                'required' => $required, 'position' => $i] + self::rules(array_intersect_key($extra, array_flip(['section', 'help', 'placeholder', 'width', 'show_if', 'client_types', 'maps_to']))));
        }
    }

    public static function addDocuments(Service $service, array $docs): void
    {
        $seen = [];
        foreach (array_values($docs) as $i => [$name, $desc, $category, $required, $extra]) {
            if (isset($seen[$name])) {
                continue;
            }
            $seen[$name] = true;
            $service->documents()->create(['name' => $name, 'description' => $desc, 'category' => $category, 'required' => $required, 'position' => $i]
                + self::rules(array_intersect_key($extra, array_flip(['show_if', 'client_types', 'multiple', 'max_age_days']))));
        }
    }

    /** [field, op, value] rules → {field, op, value} */
    private static function rules(array $extra): array
    {
        if (isset($extra['show_if'])) {
            $extra['show_if'] = array_map(fn ($r) => isset($r['field']) ? $r : ['field' => $r[0], 'op' => $r[1], 'value' => $r[2] ?? null], $extra['show_if']);
        }

        return $extra;
    }

    /** Client-facing names for the default stages (only where none is set yet). */
    public static function stageLabels(): void
    {
        foreach (self::content()['stages'] as [$name, , $label, $desc, $visible, $notify]) {
            PipelineStage::where('name', $name)->whereNull('client_label')
                ->update(['client_label' => $label, 'client_description' => $desc, 'client_visible' => $visible, 'notify_client' => $notify]);
        }
    }

    public static function slug(string $name): string
    {
        $base = Str::slug($name) ?: 'service';
        $slug = $base;
        for ($i = 2; Service::where('slug', $slug)->exists(); $i++) {
            $slug = $base.'-'.$i;
        }

        return $slug;
    }
}
