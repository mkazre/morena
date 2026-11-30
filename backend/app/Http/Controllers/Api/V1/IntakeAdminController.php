<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Bank;
use App\Models\ClientType;
use App\Models\Service;
use App\Models\ServiceDocument;
use App\Models\ServiceField;
use Database\Seeders\MackenzieSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Admin → Services & Intake: the services clients apply for, each with its questions and required documents (and
 * when each one applies), plus the kinds of client and the banks. Everything the public portal shows comes from here.
 */
class IntakeAdminController extends Controller
{
    public const FIELD_TYPES = ['text' => 'Short text', 'textarea' => 'Long text', 'number' => 'Number', 'money' => 'Amount (R)', 'date' => 'Date',
        'email' => 'Email', 'phone' => 'Phone', 'id_number' => 'ID / passport number', 'select' => 'Drop-down', 'radio' => 'Choose one (buttons)',
        'checkbox' => 'Tick all that apply', 'yesno' => 'Yes / No', 'consultant' => 'Choose a consultant'];

    public const MAPS = ['loan_amount' => 'Loan amount', 'purchase_price' => 'Purchase price / property value', 'deposit_amount' => 'Deposit',
        'property_address' => 'Property address', 'erf_number' => 'ERF number', 'applicant_id_number' => 'Applicant ID number'];

    public const CATEGORIES = ['Identity & FICA', 'Income', 'Joint applicant', 'Property', 'Business', 'Other'];

    public function index()
    {
        return [
            'services' => Service::ordered()->withCount(['fields', 'documents', 'applications'])->get(),
            'client_types' => ClientType::ordered()->get(),
            'banks' => Bank::ordered()->get(),
            'field_types' => self::FIELD_TYPES, 'maps' => self::MAPS, 'categories' => self::CATEGORIES,
        ];
    }

    public function show(Service $service)
    {
        return $service->load(['fields', 'documents'])->loadCount('applications')->toArray();
    }

    // ---- services -------------------------------------------------------------------------------------------------

    private function serviceRules(?Service $s = null): array
    {
        return [
            'name' => [$s ? 'sometimes' : 'required', 'string', 'max:120'], 'summary' => ['nullable', 'string', 'max:255'], 'description' => ['nullable', 'string', 'max:3000'],
            'icon' => ['nullable', 'string', 'max:40'], 'turnaround' => ['nullable', 'string', 'max:80'],
            'client_types' => ['nullable', 'array'], 'client_types.*' => ['string', Rule::exists('client_types', 'key')],
            'needs_credit_consent' => ['sometimes', 'boolean'], 'goes_to_banks' => ['sometimes', 'boolean'], 'active' => ['sometimes', 'boolean'], 'public' => ['sometimes', 'boolean'],
        ];
    }

    /** POST intake/services {name, …, copy_from?} — a new service, optionally starting from a copy of another one. */
    public function storeService(Request $request)
    {
        $data = $request->validate($this->serviceRules() + ['copy_from' => ['nullable', 'exists:services,id']]);
        $data['client_types'] = ($data['client_types'] ?? null) ?: null;
        $s = Service::create(collect($data)->except('copy_from')->all() + ['slug' => MackenzieSeeder::slug($data['name']), 'position' => (int) Service::max('position') + 1]);
        if (! empty($data['copy_from'])) {
            $from = Service::with(['fields', 'documents'])->find($data['copy_from']);
            foreach ($from->fields as $f) {
                $s->fields()->create(collect($f->getAttributes())->except(['id', 'service_id', 'created_at', 'updated_at'])->all());
            }
            foreach ($from->documents as $d) {
                $s->documents()->create(collect($d->getAttributes())->except(['id', 'service_id', 'created_at', 'updated_at'])->all());
            }
        }

        return $this->show($s);
    }

    public function updateService(Request $request, Service $service)
    {
        $data = $request->validate($this->serviceRules($service));
        if (array_key_exists('client_types', $data)) {
            $data['client_types'] = $data['client_types'] ?: null;
        }
        $service->update($data);

        return $this->show($service);
    }

    /** DELETE — removed if nobody applied for it yet; otherwise it is switched off (its applications keep their history). */
    public function destroyService(Service $service)
    {
        if ($service->applications()->exists()) {
            $service->update(['active' => false, 'public' => false]);

            return ['archived' => true, 'message' => 'Clients have applied for this service, so it is switched off instead of deleted.'];
        }
        $service->delete();

        return ['deleted' => true];
    }

    /** PUT intake/order {type: services|fields|documents|client_types|banks, ids: [...]} */
    public function order(Request $request)
    {
        $data = $request->validate(['type' => ['required', Rule::in(['services', 'fields', 'documents', 'client_types', 'banks'])], 'ids' => ['required', 'array'], 'ids.*' => ['integer']]);
        $model = ['services' => Service::class, 'fields' => ServiceField::class, 'documents' => ServiceDocument::class, 'client_types' => ClientType::class, 'banks' => Bank::class][$data['type']];
        foreach (array_values($data['ids']) as $i => $id) {
            $model::whereKey($id)->update(['position' => $i]);
        }

        return ['ok' => true];
    }

    // ---- questions ------------------------------------------------------------------------------------------------

    private function ruleRules(): array
    {
        return ['show_if' => ['nullable', 'array', 'max:5'], 'show_if.*.field' => ['required', 'string', 'max:60'], 'show_if.*.op' => ['required', Rule::in(['is', 'not', 'in', 'filled', 'empty', 'gt', 'lt'])],
            'show_if.*.value' => ['nullable'], 'client_types' => ['nullable', 'array'], 'client_types.*' => ['string', Rule::exists('client_types', 'key')]];
    }

    private function fieldData(Request $request, Service $service, ?ServiceField $f = null): array
    {
        $data = $request->validate([
            'label' => [$f ? 'sometimes' : 'required', 'string', 'max:160'], 'type' => [$f ? 'sometimes' : 'required', Rule::in(array_keys(self::FIELD_TYPES))],
            'key' => ['nullable', 'string', 'max:60', 'regex:/^[a-z][a-z0-9_]*$/'], 'section' => ['nullable', 'string', 'max:80'],
            'options' => ['nullable', 'array', 'max:40'], 'options.*' => ['string', 'max:120'], 'required' => ['sometimes', 'boolean'],
            'placeholder' => ['nullable', 'string', 'max:160'], 'help' => ['nullable', 'string', 'max:255'], 'width' => ['sometimes', Rule::in(['full', 'half'])],
            'maps_to' => ['nullable', Rule::in(array_keys(self::MAPS))],
        ] + $this->ruleRules(), ['key.regex' => 'The key may use small letters, numbers and _ only.']);
        $type = $data['type'] ?? $f?->type;
        if (in_array($type, ['select', 'radio', 'checkbox'], true) && empty($data['options'] ?? $f?->options)) {
            abort(422, 'Give at least one choice for this kind of question.');
        }
        if ($type === 'yesno') {
            $data['options'] = ['Yes', 'No'];
        }
        if (! $f) {
            $base = $data['key'] ?? (Str::snake(Str::limit(preg_replace('/[^A-Za-z0-9 ]/', '', $data['label']), 40, '')) ?: 'question');
            $key = $base;
            for ($i = 2; $service->fields()->where('key', $key)->exists(); $i++) {
                $key = $base.'_'.$i;
            }
            $data['key'] = $key;
        } elseif (isset($data['key']) && $data['key'] !== $f->key) {
            abort_if($service->fields()->where('key', $data['key'])->exists(), 422, 'Another question already uses that key.');
        }
        foreach (['show_if', 'client_types', 'options'] as $k) {
            if (array_key_exists($k, $data)) {
                $data[$k] = $data[$k] ? array_values($data[$k]) : null;
            }
        }

        return $data;
    }

    public function storeField(Request $request, Service $service)
    {
        $service->fields()->create($this->fieldData($request, $service) + ['position' => (int) $service->fields()->max('position') + 1]);

        return $this->show($service->fresh());
    }

    public function updateField(Request $request, Service $service, ServiceField $field)
    {
        abort_unless($field->service_id === $service->id, 404);
        $old = $field->key;
        $field->update($this->fieldData($request, $service, $field));
        if ($field->key !== $old) { // keep the rules that point at it working
            foreach ([$service->fields, $service->documents] as $items) {
                foreach ($items as $it) {
                    if ($it->show_if) {
                        $it->update(['show_if' => array_map(fn ($r) => ($r['field'] ?? $r[0] ?? null) === $old ? ['field' => $field->key, 'op' => $r['op'] ?? $r[1], 'value' => $r['value'] ?? $r[2] ?? null] : $r, $it->show_if)]);
                    }
                }
            }
        }

        return $this->show($service->fresh());
    }

    public function destroyField(Service $service, ServiceField $field)
    {
        abort_unless($field->service_id === $service->id, 404);
        $used = collect([$service->fields, $service->documents])->flatten()->filter(fn ($it) => collect($it->show_if ?? [])->contains(fn ($r) => ($r['field'] ?? $r[0] ?? null) === $field->key));
        abort_if($used->isNotEmpty(), 422, 'Other questions or documents depend on this answer ('.$used->pluck('label')->merge($used->pluck('name'))->filter()->take(3)->implode(', ').'). Change those first.');
        $field->delete();

        return $this->show($service->fresh());
    }

    // ---- documents ------------------------------------------------------------------------------------------------

    private function docData(Request $request, ?ServiceDocument $d = null): array
    {
        $data = $request->validate([
            'name' => [$d ? 'sometimes' : 'required', 'string', 'max:160'], 'description' => ['nullable', 'string', 'max:500'],
            'category' => ['nullable', 'string', 'max:40'], 'required' => ['sometimes', 'boolean'], 'multiple' => ['sometimes', 'boolean'],
            'max_age_days' => ['nullable', 'integer', 'between:1,730'],
        ] + $this->ruleRules());
        foreach (['show_if', 'client_types'] as $k) {
            if (array_key_exists($k, $data)) {
                $data[$k] = $data[$k] ? array_values($data[$k]) : null;
            }
        }

        return $data;
    }

    public function storeDocument(Request $request, Service $service)
    {
        $service->documents()->create($this->docData($request) + ['position' => (int) $service->documents()->max('position') + 1]);

        return $this->show($service->fresh());
    }

    public function updateDocument(Request $request, Service $service, ServiceDocument $document)
    {
        abort_unless($document->service_id === $service->id, 404);
        $document->update($this->docData($request, $document));

        return $this->show($service->fresh());
    }

    public function destroyDocument(Service $service, ServiceDocument $document)
    {
        abort_unless($document->service_id === $service->id, 404);
        $document->delete(); // applications keep their own copy of the document's name

        return $this->show($service->fresh());
    }

    // ---- client types and banks -----------------------------------------------------------------------------------

    public function saveClientType(Request $request, ?ClientType $type = null)
    {
        $data = $request->validate([
            'name' => [$type ? 'sometimes' : 'required', 'string', 'max:80'], 'description' => ['nullable', 'string', 'max:255'], 'icon' => ['nullable', 'string', 'max:40'],
            'is_business' => ['sometimes', 'boolean'], 'is_partner' => ['sometimes', 'boolean'], 'active' => ['sometimes', 'boolean'],
        ]);
        if ($type) {
            $type->update($data);
        } else {
            $key = Str::snake(Str::limit(preg_replace('/[^A-Za-z ]/', '', $data['name']), 30, '')) ?: 'client';
            for ($i = 2, $k = $key; ClientType::where('key', $k)->exists(); $i++) {
                $k = $key.'_'.$i;
            }
            ClientType::create($data + ['key' => $k, 'position' => (int) ClientType::max('position') + 1]);
        }

        return $this->index();
    }

    public function destroyClientType(ClientType $type)
    {
        if (\App\Models\ClientProfile::where('client_type', $type->key)->exists()) {
            $type->update(['active' => false]);
        } else {
            $type->delete();
        }

        return $this->index();
    }

    public function saveBank(Request $request, ?Bank $bank = null)
    {
        $data = $request->validate([
            'name' => [$bank ? 'sometimes' : 'required', 'string', 'max:80'], 'color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'contact_name' => ['nullable', 'string', 'max:120'], 'contact_email' => ['nullable', 'email', 'max:160'], 'contact_phone' => ['nullable', 'string', 'max:30'],
            'active' => ['sometimes', 'boolean'],
        ]);
        $bank ? $bank->update($data) : Bank::create($data + ['position' => (int) Bank::max('position') + 1]);

        return $this->index();
    }

    public function destroyBank(Bank $bank)
    {
        if (\App\Models\BankSubmission::where('bank_id', $bank->id)->exists()) {
            $bank->update(['active' => false]);
        } else {
            $bank->delete();
        }

        return $this->index();
    }
}
