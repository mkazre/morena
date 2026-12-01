<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\ApplicationDocument;
use App\Models\ApplicationFile;
use App\Models\ClientType;
use App\Models\Service;
use App\Models\Setting;
use App\Models\Staff;
use App\Services\FileStore;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The public side of the client portal: what Mackenzie offers, each service's form, and drafts. Anyone can fill in an
 * application and upload documents before they have an account — the draft is tied to a secret their browser keeps
 * (X-Draft-Token) — and they sign in or register only to submit it.
 */
class PortalController extends Controller
{
    public const FILE_TYPES = 'pdf,jpg,jpeg,png,heic,heif,webp,doc,docx';

    public const MAX_KB = 15360;

    /** GET portal/info — company, services, client types and consultants for the public pages. */
    public function info()
    {
        $s = Setting::current();

        return [
            'company' => ['name' => $s->company_name, 'system_name' => $s->system_name ?: $s->company_name.' CRM', 'phone' => $s->company_phone, 'email' => $s->company_email,
                'address' => $s->company_address, 'website' => $s->company_website, 'whatsapp' => $s->support_whatsapp, 'hours' => $s->office_hours,
                'compliance' => $s->compliance_line, 'welcome' => $s->portal_welcome],
            'client_types' => ClientType::ordered()->where('active', true)->get(['key', 'name', 'description', 'icon', 'is_business', 'is_partner']),
            'services' => Service::ordered()->where('active', true)->where('public', true)->get()->map(fn ($sv) => self::serviceCard($sv)),
            'consultants' => self::consultants(),
            'prime_rate' => (float) config('morena.prime_rate'),
            'transfer_duty' => config('morena.transfer_duty'),
            'banks_count' => \App\Models\Bank::where('active', true)->count(),
        ];
    }

    public static function serviceCard(Service $s): array
    {
        return ['id' => $s->id, 'slug' => $s->slug, 'name' => $s->name, 'summary' => $s->summary, 'description' => $s->description, 'icon' => $s->icon,
            'turnaround' => $s->turnaround, 'client_types' => $s->client_types, 'needs_credit_consent' => $s->needs_credit_consent, 'goes_to_banks' => $s->goes_to_banks];
    }

    /** Active consultants a client may choose (name only). */
    public static function consultants(): array
    {
        return Staff::query()->where('status', '!=', 'terminated')
            ->whereHas('user', fn ($u) => $u->where('status', 'active')->whereHas('roles', fn ($r) => $r->where('name', 'agent')))
            ->with('user:id,name')->get()->sortBy('user.name')->map(fn ($s) => ['id' => $s->id, 'name' => $s->user->name])->values()->all();
    }

    /** GET portal/invites/{token} — a consultant's personal link: which service, who sent it, the client's details. */
    public function invite(string $token)
    {
        $i = \App\Models\ApplicationInvite::where('token', $token)->with(['service', 'staff.user'])->firstOrFail();
        abort_unless($i->usable() && $i->service->active, 410, 'This link has expired. Please ask your consultant for a new one.');
        $i->increment('opened');

        return ['service' => $i->service->slug, 'consultant' => $i->staff?->user?->name, 'client_name' => $i->client_name, 'client_email' => $i->client_email,
            'client_phone' => $i->client_phone, 'note' => $i->note];
    }

    /** GET portal/services/{slug} — the whole form: questions and documents with their rules (the browser shows what applies). */
    public function service(string $slug)
    {
        $s = Service::where('slug', $slug)->where('active', true)->with(['fields', 'documents'])->firstOrFail();

        return self::serviceCard($s) + [
            'fields' => $s->fields->where('type', '!=', 'consultant')->values()->map(fn ($f) => $f->only(['key', 'label', 'type', 'options', 'required', 'placeholder', 'help', 'width', 'section', 'show_if', 'client_types']))->values(),
            'documents' => $s->documents->map(fn ($d) => $d->only(['id', 'name', 'description', 'category', 'required', 'multiple', 'max_age_days', 'show_if', 'client_types']))->values(),
        ];
    }

    // ---- drafts ---------------------------------------------------------------------------------------------------

    /** The draft, if the caller owns it (signed in as its owner, or holding its secret). */
    public static function draft(Request $request, int $id): Application
    {
        $app = Application::where('id', $id)->where('status', 'draft')->firstOrFail();
        $user = $request->user('web');
        $token = (string) $request->header('X-Draft-Token');
        $mine = ($user && $app->user_id === $user->id) || (! $app->user_id && $token !== '' && $app->draft_token && hash_equals($app->draft_token, hash('sha256', $token)));
        abort_unless($mine, 404);

        return $app;
    }

    /** POST portal/drafts (new) or PUT portal/drafts/{id} — save the answers so far. Returns the documents that apply. */
    public function save(Request $request, ?int $id = null)
    {
        $data = $request->validate([
            'service' => [$id ? 'sometimes' : 'required', 'string', Rule::exists('services', 'slug')->where('active', true)],
            'client_type' => ['nullable', 'string', Rule::exists('client_types', 'key')->where('active', true)],
            'answers' => ['present', 'array'],
            'invite' => ['nullable', 'string', 'max:64'],
        ]);
        $user = $request->user('web');
        if ($user && ! $user->isPortalClient()) {
            abort(403, 'Staff accounts cannot apply here. Sign out, or use a private window.');
        }
        $answers = collect($data['answers'])->map(fn ($v) => is_string($v) ? mb_substr($v, 0, 2000) : (is_array($v) ? array_slice(array_map('strval', $v), 0, 30) : $v))->take(150)->all();
        $type = $user?->clientProfile?->client_type ?? ($data['client_type'] ?? null);

        if ($id) {
            $app = self::draft($request, $id);
            $app->update(['answers' => $answers, 'client_type' => $type]);
        } else {
            $token = (string) $request->header('X-Draft-Token');
            abort_if(! $user && strlen($token) < 32, 422, 'Your browser did not send a draft key. Please reload the page.');
            $service = Service::where('slug', $data['service'])->firstOrFail();
            abort_unless($service->allows($type), 422, 'This service is not available for your kind of account.');
            // A consultant's personal link (for this service) travels with the draft, so the application comes back to them.
            $invite = ! empty($data['invite']) ? \App\Models\ApplicationInvite::where('token', $data['invite'])->where('service_id', $service->id)->first() : null;
            $app = Application::create(['service_id' => $service->id, 'user_id' => $user?->id, 'client_type' => $type, 'answers' => $answers,
                'draft_token' => $user ? null : hash('sha256', $token), 'status' => 'draft', 'invite_id' => $invite?->usable() ? $invite->id : null]);
        }
        $app->syncDocuments();

        return self::draftView($app->fresh());
    }

    public function show(Request $request, int $id)
    {
        return self::draftView(self::draft($request, $id));
    }

    public function destroy(Request $request, int $id)
    {
        $app = self::draft($request, $id);
        self::purge($app);

        return response()->noContent();
    }

    public static function purge(Application $app): void
    {
        foreach ($app->documents()->with('files')->get() as $d) {
            foreach ($d->files as $f) {
                rescue(fn () => \Illuminate\Support\Facades\Storage::delete($f->path));
            }
        }
        $app->delete();
    }

    public static function draftView(Application $app): array
    {
        $app->loadMissing(['service', 'documents.files']);

        return ['id' => $app->id, 'service' => $app->service->slug, 'client_type' => $app->client_type, 'answers' => $app->answers ?? (object) [],
            'documents' => $app->documents->map(fn ($d) => self::docView($d))->values(), 'updated_at' => $app->updated_at?->toIso8601String()];
    }

    public static function docView(ApplicationDocument $d, bool $staff = false): array
    {
        return ['id' => $d->id, 'name' => $d->name, 'description' => $d->description, 'required' => $d->required, 'status' => $d->status,
            'status_label' => ApplicationDocument::STATUSES[$d->status] ?? $d->status, 'review_note' => $d->review_note, 'due_on' => $d->due_on?->toDateString(),
            'requested' => (bool) $d->requested_by, 'category' => $d->serviceDocument?->category ?? ($d->requested_by ? 'Requested by your consultant' : null),
            'multiple' => (bool) ($d->serviceDocument?->multiple ?? true), 'max_age_days' => $d->serviceDocument?->max_age_days,
            'files' => $d->files->map(fn ($f) => ['id' => $f->id, 'name' => $f->original_name, 'size' => $f->size, 'at' => $f->created_at?->toIso8601String(),
                'can_delete' => ! in_array($d->status, ['accepted', 'waived'], true)] + ($staff ? ['url' => '/api/v1/applications/files/'.$f->id] : []))->values()];
    }

    /** POST portal/drafts/{id}/documents/{doc}/files — upload to a draft (before the client has an account). */
    public function upload(Request $request, int $id, int $doc)
    {
        $app = self::draft($request, $id);
        $d = $app->documents()->findOrFail($doc);

        return self::store($request, $d, $request->user('web'));
    }

    /** Saves the uploaded files on a document; it goes back to "being checked". */
    public static function store(Request $request, ApplicationDocument $d, $by): array
    {
        abort_if(in_array($d->status, ['accepted', 'waived'], true), 422, 'This document is already accepted.');
        $request->validate(['files' => ['required', 'array', 'min:1', 'max:10'], 'files.*' => ['file', 'mimes:'.self::FILE_TYPES, 'max:'.self::MAX_KB]],
            ['files.*.mimes' => 'Upload a PDF, photo (JPG, PNG, HEIC) or Word document.', 'files.*.max' => 'Each file can be up to 15 MB.']);
        abort_if($d->files()->count() + count($request->file('files')) > 20, 422, 'That is more files than this document needs.');
        $store = app(FileStore::class);
        foreach ($request->file('files') as $file) {
            $d->files()->create(['path' => $store->put($file, 'applications/'.$d->application_id), 'original_name' => mb_substr($file->getClientOriginalName(), 0, 250),
                'mime' => $file->getMimeType(), 'size' => $file->getSize(), 'uploaded_by' => $by?->id, 'created_at' => now()]);
        }
        $d->update(['status' => 'uploaded', 'review_note' => null]);

        return self::docView($d->fresh('files'));
    }

    /** DELETE portal/drafts/{id}/files/{file} */
    public function deleteFile(Request $request, int $id, int $file)
    {
        $app = self::draft($request, $id);
        $f = ApplicationFile::whereHas('document', fn ($q) => $q->where('application_id', $app->id))->findOrFail($file);

        return self::removeFile($f);
    }

    public static function removeFile(ApplicationFile $f): array
    {
        $d = $f->document;
        abort_if(in_array($d->status, ['accepted', 'waived'], true), 422, 'This document is already accepted.');
        rescue(fn () => \Illuminate\Support\Facades\Storage::delete($f->path));
        $f->delete();
        if (! $d->files()->exists()) {
            $d->update(['status' => 'outstanding']);
        }

        return self::docView($d->fresh('files'));
    }
}
