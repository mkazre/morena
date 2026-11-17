<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\DocumentAccessLog;
use App\Models\DocumentCategory;
use App\Models\Staff;
use App\Models\StaffDocumentType;
use App\Services\FileStore;
use App\Services\Mailer;
use App\Services\Notifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Staff documents: HR sets out what everyone must have on file (staff-document-types) and tracks who is missing what.
 * HR/admin upload and replace for anyone; staff upload their own where the requirement allows it (my-staff-documents).
 * Deleting goes through the Archive (admin), like every other document.
 */
class StaffDocumentController extends Controller
{
    /** GET /staff-documents?status=active|inactive|all — the whole team's checklist. */
    public function index(Request $request)
    {
        $status = $request->input('status', 'active');
        $types = StaffDocumentType::ordered()->get();
        $staff = Staff::with(['user', 'branch'])->whereHas('user')
            ->when($status === 'active', fn ($q) => $q->active())
            ->when($status === 'inactive', fn ($q) => $q->where('status', 'terminated'))
            ->get()->sortBy(fn ($s) => $s->user->name)->values();
        $docs = $this->docsFor($staff->pluck('id')->all());

        $rows = $staff->map(fn (Staff $s) => $this->person($s) + ['checklist' => StaffDocumentType::checklist($s, $types, $docs->get($s->id, collect()))]);

        return [
            'types' => $types->map->present()->values(),
            'staff' => $rows,
            'totals' => [
                'staff' => $rows->count(),
                'complete' => $rows->filter(fn ($r) => $r['checklist']['missing'] === 0 && $r['checklist']['expired'] === 0)->count(),
                'missing' => $rows->sum(fn ($r) => $r['checklist']['missing']),
                'expiring' => $rows->sum(fn ($r) => $r['checklist']['expiring']),
                'expired' => $rows->sum(fn ($r) => $r['checklist']['expired']),
            ],
            'options' => ['applies_to' => StaffDocumentType::APPLIES_TO, 'stages' => StaffDocumentType::STAGES],
        ];
    }

    /** GET /staff-documents/{staff} — one person's checklist (Staff Profile). */
    public function show(Staff $staff)
    {
        return $this->personPayload($staff);
    }

    /** GET /my-staff-documents — your own checklist. */
    public function mine(Request $request)
    {
        $staff = $request->user()->staff;
        abort_unless($staff, 422, 'Your login is not linked to a staff profile yet — ask HR to add you in the Staff Directory.');

        return $this->personPayload($staff);
    }

    /** POST /staff-documents/{staff}/{type} (file?, expires_on?) — upload, replace (new version) or just change the expiry date. */
    public function upload(Request $request, Staff $staff, StaffDocumentType $type, FileStore $files)
    {
        $this->save($request, $staff, $type, $files);

        return $this->personPayload($staff);
    }

    /** POST /my-staff-documents/{type} — staff upload their own copy (if HR allows staff to upload that document). */
    public function uploadMine(Request $request, StaffDocumentType $type, FileStore $files, Notifier $notifier)
    {
        $staff = $request->user()->staff;
        abort_unless($staff, 422, 'Your login is not linked to a staff profile yet.');
        abort_unless($type->staff_can_upload, 403, 'HR uploads the '.$type->name.' for you.');
        $doc = $this->save($request, $staff, $type, $files);
        $notifier->send($notifier->role(['admin', 'hr']), 'staff_document', $staff->user->name.' uploaded their '.$type->name,
            'Version '.$doc->version.($doc->expires_on ? ' · expires '.$doc->expires_on->format('j M Y') : ''), '/hr/StaffDocuments.html?staff='.$staff->id);

        return $this->personPayload($staff);
    }

    /** POST /staff-documents/{staff}/remind — bell + email listing what is still missing or expired. */
    public function remind(Request $request, Staff $staff, Notifier $notifier, Mailer $mailer)
    {
        $list = collect(StaffDocumentType::checklist($staff, StaffDocumentType::ordered()->get(), $this->docsFor([$staff->id])->get($staff->id, collect()))['items'])
            ->whereIn('status', ['missing', 'expired', 'expiring'])->values();
        abort_if($list->isEmpty(), 422, $staff->user->name.'\'s file is complete — nothing to remind them about.');

        $lines = $list->map(fn ($i) => '• '.$i['name'].' — '.['missing' => 'not on file yet', 'expired' => 'expired', 'expiring' => 'expires soon'][$i['status']]
            .($i['staff_can_upload'] ? '' : ' (HR will arrange this with you)'))->implode("\n");
        $notifier->send($staff->user, 'reminder', 'Please upload your outstanding staff documents', $list->pluck('name')->implode(', '), '/work/StaffFile.html');
        $mailer->send($staff->user->email, 'Outstanding documents for your staff file',
            'Hi '.\Illuminate\Support\Str::before($staff->user->name, ' ').",\n\nHR still needs the following for your staff file:\n\n".$lines
            ."\n\nYou can upload them in the CRM under Workspace → My Staff File: ".url('/work/StaffFile.html')."\n\nThank you.",
            $staff, $request->user());

        return ['ok' => true, 'sent_to' => $staff->user->email, 'count' => $list->count()];
    }

    // ---- requirements (the list HR sets out) -----------------------------------------------------

    public function storeType(Request $request)
    {
        $type = StaffDocumentType::create($this->validatedType($request) + ['position' => (int) StaffDocumentType::max('position') + 1]);

        return $type->present();
    }

    public function updateType(Request $request, StaffDocumentType $type)
    {
        $type->update($this->validatedType($request, partial: true));

        return $type->present();
    }

    /** Removing a requirement keeps the documents already uploaded against it (they stay on the person's file). */
    public function destroyType(StaffDocumentType $type)
    {
        $type->delete();

        return response()->noContent();
    }

    /** POST /staff-document-types/reorder {ids: [..]} */
    public function reorder(Request $request)
    {
        $ids = $request->validate(['ids' => ['required', 'array'], 'ids.*' => ['integer']])['ids'];
        DB::transaction(fn () => collect($ids)->each(fn ($id, $i) => StaffDocumentType::whereKey($id)->update(['position' => $i])));

        return StaffDocumentType::ordered()->get()->map->present()->values();
    }

    // ---- helpers ---------------------------------------------------------------------------------

    private function save(Request $request, Staff $staff, StaffDocumentType $type, FileStore $files): Document
    {
        $data = $request->validate([
            'file' => ['nullable', 'file', 'mimes:'.FileStore::ALLOWED_MIMES, 'max:'.FileStore::MAX_KB],
            'expires_on' => [$type->has_expiry && $request->hasFile('file') ? 'required' : 'nullable', 'date'],
            'note' => ['nullable', 'string', 'max:255'],
        ], ['expires_on.required' => 'Enter the date the '.$type->name.' expires.']);
        $existing = Document::where('linked_model_type', Staff::class)->where('linked_model_id', $staff->id)
            ->where('staff_document_type_id', $type->id)->latest('id')->first();
        $file = $request->file('file');
        abort_unless($file || $existing, 422, 'Choose the file to upload.');
        $user = $request->user();

        return DB::transaction(function () use ($existing, $file, $data, $staff, $type, $files, $user) {
            if (! $file) {
                $existing->update(['expires_on' => $data['expires_on'] ?? null]);
                DocumentAccessLog::record($existing, 'tagged', $user, 'Expiry '.($existing->expires_on?->format('j M Y') ?? 'cleared'));

                return $existing;
            }
            $path = $files->put($file, 'staff-documents/'.$staff->id);
            $ext = strtolower($file->getClientOriginalExtension() ?: $file->extension());
            if ($existing) {
                // Replace = a new version; earlier versions stay in the document's history (Records Hub).
                $next = ($existing->versions()->max('version') ?? 0) + 1;
                $existing->versions()->create(['version' => $next, 'file_path' => $path, 'original_name' => $file->getClientOriginalName(),
                    'size_bytes' => $file->getSize(), 'note' => $data['note'] ?? 'Replaced', 'uploaded_by' => $user->id, 'created_at' => now()]);
                $existing->update(['version' => $next, 'file_path' => $path, 'size_bytes' => $file->getSize(), 'mime_type' => $file->getMimeType(),
                    'expires_on' => $data['expires_on'] ?? null, 'name' => $type->name.' — '.$staff->user->name.'.'.$ext]);
                DocumentAccessLog::record($existing, 'new_version', $user, 'v'.$next);

                return $existing->fresh();
            }
            $category = DocumentCategory::firstOrCreate(['name' => 'Staff / HR'], ['retention_years' => 5, 'retention_group' => 'Staff / HR records', 'retention_basis' => 'end of employment']);

            return Document::create([
                'name' => $type->name.' — '.$staff->user->name.'.'.$ext, 'category_id' => $category->id,
                'linked_model_type' => Staff::class, 'linked_model_id' => $staff->id, 'staff_document_type_id' => $type->id,
                'expires_on' => $data['expires_on'] ?? null, 'version' => 1, 'file_path' => $path, 'size_bytes' => $file->getSize(),
                'mime_type' => $file->getMimeType(), 'uploaded_by' => $user->id, 'retention_expires_at' => now()->addYears($category->retention_years),
            ]);
        });
    }

    /** @return \Illuminate\Support\Collection<int, \Illuminate\Support\Collection<int, Document>> keyed by staff id */
    private function docsFor(array $staffIds)
    {
        return Document::where('linked_model_type', Staff::class)->whereIn('linked_model_id', $staffIds)
            ->whereNotNull('staff_document_type_id')->get()->groupBy('linked_model_id');
    }

    private function person(Staff $s): array
    {
        return ['staff_id' => $s->id, 'name' => $s->user->name, 'initials' => $s->user->initials(), 'photo_url' => $s->user->photoUrl(),
            'title' => $s->role_title, 'branch' => $s->branch?->name, 'department' => $s->department, 'active' => $s->status !== 'terminated',
            'email' => $s->user->email];
    }

    private function personPayload(Staff $staff): array
    {
        $staff->loadMissing('user', 'branch');

        return $this->person($staff) + ['checklist' => StaffDocumentType::checklist($staff, StaffDocumentType::ordered()->get(), $this->docsFor([$staff->id])->get($staff->id, collect()))];
    }

    private function validatedType(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'name' => [$req, 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:255'],
            'applies_to' => [$req, Rule::in(array_keys(StaffDocumentType::APPLIES_TO))],
            'stage' => [$req, Rule::in(array_keys(StaffDocumentType::STAGES))],
            'required' => ['sometimes', 'boolean'],
            'has_expiry' => ['sometimes', 'boolean'],
            'staff_can_upload' => ['sometimes', 'boolean'],
        ]);
    }
}
