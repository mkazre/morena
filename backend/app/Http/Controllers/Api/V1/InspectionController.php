<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Inspection;
use App\Models\InspectionMedia;
use App\Models\Listing;
use App\Models\User;
use App\Services\InspectionService;
use App\Support\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Property Condition Report & Defect Inspection (Addendum Annexure A).
 * Agents see and do their own; branch managers their branch; admins everything.
 */
class InspectionController extends Controller
{
    public const PHOTO_MIMES = ['image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif'];

    public const VIDEO_MIMES = ['video/mp4', 'video/quicktime', 'video/3gpp', 'video/webm', 'video/x-m4v'];

    public function __construct(private InspectionService $svc) {}

    public static function scoped(User $user): Builder
    {
        return Scope::apply(Inspection::query(), $user, fn ($q, $staffId) => $q->where('agent_id', $staffId));
    }

    private function find(Request $request, int $id): Inspection
    {
        return self::scoped($request->user())->with(['agent.user', 'incoming', 'media'])->findOrFail($id);
    }

    private function editable(Request $request, Inspection $i): void
    {
        abort_if($i->isLocked(), 423, 'This report is completed and locked. An administrator can reopen it.');
    }

    /** GET /inspections/template — room types, items and condition scale (the web and app render from it). */
    public function template()
    {
        $types = collect(config('inspections.room_types'))->map(fn ($d, $k) => [
            'type' => $k, 'label' => $d['label'], 'repeatable' => $d['repeatable'],
            'items' => array_map(fn ($l) => ['key' => InspectionService::itemKey($l), 'label' => $l, 'rating' => in_array($l, config('inspections.rating_items'), true)], $d['items']),
        ])->values();

        return [
            'conditions' => collect(config('inspections.conditions'))->map(fn ($l, $k) => ['value' => $k, 'label' => $l])->values(),
            'room_types' => $types, 'meters' => config('inspections.meters'), 'acknowledgements' => config('inspections.acknowledgements'),
            'declaration' => config('inspections.declaration'),
            'upload' => ['chunk_bytes' => config('inspections.chunk_mb') * 1024 * 1024, 'max_photo_mb' => config('inspections.max_photo_mb'),
                'max_video_mb' => config('inspections.max_video_mb'), 'photo_types' => self::PHOTO_MIMES, 'video_types' => self::VIDEO_MIMES],
        ];
    }

    public function index(Request $request)
    {
        $q = self::scoped($request->user())->with(['agent.user'])->withCount('media')
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->input('type')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->when($request->filled('search'), function ($q) use ($request) {
                $like = '%'.$request->string('search').'%';
                $q->where(fn ($w) => $w->where('property_address', 'like', $like)->orWhere('tenant_name', 'like', $like)->orWhere('reference', 'like', $like));
            })
            ->latest('id');

        return ['data' => $q->limit(300)->get()->map(fn ($i) => $this->summary($i))];
    }

    private function summary(Inspection $i): array
    {
        return [
            'id' => $i->id, 'reference' => $i->reference, 'type' => $i->type, 'status' => $i->status,
            'property_address' => $i->property_address, 'tenant_name' => $i->tenant_name, 'agent' => $i->agent?->user?->name,
            'inspection_date' => $i->inspection_date?->toDateString(), 'progress' => $i->progress(),
            'media_count' => $i->media_count ?? $i->media()->count(), 'completed_at' => $i->completed_at?->toIso8601String(),
            'incoming_id' => $i->incoming_id, 'created_at' => $i->created_at->toIso8601String(),
        ];
    }

    /** POST /inspections {type, incoming_id?, listing_id?, agent_id?} — creates a draft with the standard rooms. */
    public function store(Request $request)
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(['incoming', 'outgoing'])],
            'incoming_id' => ['nullable', 'integer'],
            'listing_id' => ['nullable', 'exists:listings,id'],
            'agent_id' => ['nullable', 'exists:staff,id'],
        ]);
        $user = $request->user();
        $agentId = $user->hasAnyRole(['admin', 'branch_manager']) ? ($data['agent_id'] ?? $user->staff?->id) : $user->staff?->id;
        $attrs = ['type' => $data['type'], 'status' => 'draft', 'agent_id' => $agentId, 'created_by' => $user->id,
            'branch_id' => $user->staff?->branch_id ?? $user->branch_id, 'inspection_date' => now()->toDateString(), 'inspection_time' => now()->format('H:i'),
            'landlord_agent_name' => $user->name, 'reference' => 'INS-'.Str::upper(Str::random(8))];

        if (! empty($data['incoming_id'])) {
            $in = self::scoped($user)->findOrFail($data['incoming_id']);
            abort_unless($in->type === 'incoming', 422, 'Pick an incoming inspection to start the outgoing one from.');
            $attrs += collect($in->only(['listing_id', 'tenant_name', 'tenant2_name', 'telephone', 'cellphone', 'email', 'property_address', 'lease_start', 'lease_end', 'has_pets']))->all();
            $attrs['incoming_id'] = $in->id;
            $attrs['rooms'] = $this->svc->roomsFrom($in);
        } else {
            $attrs['rooms'] = $this->svc->defaultRooms();
        }
        if (! empty($data['listing_id']) && empty($attrs['property_address'])) {
            $l = Listing::find($data['listing_id']);
            $attrs['listing_id'] = $l->id;
            $attrs['property_address'] = trim($l->title.', '.$l->suburb, ', ');
        }
        $i = Inspection::create($attrs);

        return $this->show($request, $i->id);
    }

    public function show(Request $request, int $id)
    {
        $i = $this->find($request, $id);
        $sig = collect($i->signatures ?? [])->map(fn ($s, $role) => ['name' => $s['name'] ?? null, 'at' => $s['at'] ?? null,
            'url' => URL::temporarySignedRoute('inspection.signature', now()->addHours(12), ['inspection' => $i->id, 'role' => $role])]);

        return $this->summary($i) + [
            'listing_id' => $i->listing_id, 'inspection_time' => $i->inspection_time,
            'tenant2_name' => $i->tenant2_name, 'telephone' => $i->telephone, 'cellphone' => $i->cellphone, 'email' => $i->email,
            'landlord_agent_name' => $i->landlord_agent_name, 'lease_start' => $i->lease_start?->toDateString(), 'lease_end' => $i->lease_end?->toDateString(),
            'rooms' => $i->rooms ?? [], 'meters' => $i->meters ?? [], 'keys_count' => $i->keys_count, 'remotes_count' => $i->remotes_count,
            'keys_notes' => $i->keys_notes, 'comments' => $i->comments, 'has_pets' => $i->has_pets,
            'ack_house_rules' => $i->ack_house_rules, 'ack_pet_vaccinations' => $i->ack_pet_vaccinations,
            'signatures' => $sig, 'media' => $i->media->sortBy('id')->values()->map->present(),
            'comparison' => $this->svc->comparison($i), 'missing' => $this->svc->missing($i),
            'can_edit' => ! $i->isLocked(), 'can_reopen' => $i->isLocked() && $request->user()->hasRole('admin'),
            'declaration' => strtr(config('inspections.declaration'), [':type' => $i->type, ':date' => $i->inspection_date?->format('j F Y') ?? '—', ':time' => $i->inspection_time ?? '—']),
        ];
    }

    /** PUT /inspections/{id} — any subset of the fields (each step saves on its own). */
    public function update(Request $request, int $id)
    {
        $i = $this->find($request, $id);
        $this->editable($request, $i);
        $data = $request->validate([
            'inspection_date' => ['sometimes', 'nullable', 'date'], 'inspection_time' => ['sometimes', 'nullable', 'date_format:H:i'],
            'tenant_name' => ['sometimes', 'nullable', 'string', 'max:255'], 'tenant2_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'telephone' => ['sometimes', 'nullable', 'string', 'max:30'], 'cellphone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'email' => ['sometimes', 'nullable', 'email'], 'property_address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'landlord_agent_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'lease_start' => ['sometimes', 'nullable', 'date'], 'lease_end' => ['sometimes', 'nullable', 'date'],
            'listing_id' => ['sometimes', 'nullable', 'exists:listings,id'],
            // Every nested field needs a rule, or validate() drops it; values are then cleaned against the template.
            'rooms' => ['sometimes', 'array', 'max:40'], 'rooms.*.type' => ['required_with:rooms', 'string'],
            'rooms.*.key' => ['nullable', 'string', 'max:40'], 'rooms.*.name' => ['nullable', 'string', 'max:80'], 'rooms.*.items' => ['array'],
            'rooms.*.items.*.key' => ['required', 'string', 'max:60'], 'rooms.*.items.*.condition' => ['nullable', 'string', 'max:20'],
            'rooms.*.items.*.rating' => ['nullable'], 'rooms.*.items.*.notes' => ['nullable', 'string', 'max:2000'], 'rooms.*.items.*.cost' => ['nullable'],
            'meters' => ['sometimes', 'array'], 'meters.*' => ['nullable', 'string', 'max:40'],
            'keys_count' => ['sometimes', 'nullable', 'integer', 'between:0,200'], 'remotes_count' => ['sometimes', 'nullable', 'integer', 'between:0,50'],
            'keys_notes' => ['sometimes', 'nullable', 'string', 'max:1000'], 'comments' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'has_pets' => ['sometimes', 'boolean'], 'ack_house_rules' => ['sometimes', 'boolean'], 'ack_pet_vaccinations' => ['sometimes', 'boolean'],
        ]);
        if (isset($data['rooms'])) {
            $data['rooms'] = $this->svc->clean($data['rooms']);
        }
        if (isset($data['meters'])) {
            $data['meters'] = collect($data['meters'])->only(array_keys(config('inspections.meters')))->all();
        }
        $i->update($data);

        return $this->show($request, $id);
    }

    /**
     * POST /inspections/{id}/media — one photo/video, optionally in chunks:
     * {upload_id, index, total, filename, mime, room_key?, item_key?, caption?} + `chunk` (file) or `data` (base64).
     */
    public function upload(Request $request, int $id)
    {
        $i = $this->find($request, $id);
        $this->editable($request, $i);
        $d = $request->validate([
            'upload_id' => ['required', 'string', 'regex:/^[A-Za-z0-9-]{8,64}$/'], 'index' => ['required', 'integer', 'min:0'], 'total' => ['required', 'integer', 'min:1', 'max:400'],
            'filename' => ['required', 'string', 'max:200'], 'mime' => ['required', Rule::in([...self::PHOTO_MIMES, ...self::VIDEO_MIMES])],
            'room_key' => ['nullable', 'string', 'max:40'], 'item_key' => ['nullable', 'string', 'max:60'], 'caption' => ['nullable', 'string', 'max:200'],
            'chunk' => ['required_without:data', 'file', 'max:'.(config('inspections.chunk_mb') * 1024 + 512)], 'data' => ['required_without:chunk', 'string'],
        ]);
        $bytes = $request->hasFile('chunk') ? file_get_contents($request->file('chunk')->getRealPath()) : base64_decode(preg_replace('/^data:[^,]+,/', '', $d['data']), true);
        abort_if($bytes === false || $bytes === '', 422, 'The upload chunk was empty or not valid.');

        // Chunks are put together on the server's own disk, checked, then stored on the files disk (Bunny in production).
        $tmpDisk = Storage::disk('local');
        $dir = 'inspections/chunks/'.$request->user()->id.'-'.$d['upload_id'];
        $tmpDisk->put($dir.'/'.str_pad((string) $d['index'], 4, '0', STR_PAD_LEFT), $bytes);
        $have = count($tmpDisk->files($dir));
        if ($have < $d['total']) {
            return ['status' => 'partial', 'received' => $have, 'total' => $d['total']];
        }

        $isVideo = str_starts_with($d['mime'], 'video/');
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/heic' => 'heic', 'image/heif' => 'heif',
            'video/mp4' => 'mp4', 'video/quicktime' => 'mov', 'video/3gpp' => '3gp', 'video/webm' => 'webm', 'video/x-m4v' => 'm4v'][$d['mime']];
        $final = 'inspections/'.$i->id.'/'.Str::uuid().'.'.$ext;
        $assembled = $dir.'.assembled';
        $out = fopen($tmpDisk->path($assembled), 'wb');
        abort_unless($out, 500, 'Could not store the file.');
        foreach (collect($tmpDisk->files($dir))->sort()->values() as $part) {
            fwrite($out, $tmpDisk->get($part));
        }
        fclose($out);
        $tmpDisk->deleteDirectory($dir);

        $size = $tmpDisk->size($assembled);
        $limit = ($isVideo ? config('inspections.max_video_mb') : config('inspections.max_photo_mb')) * 1024 * 1024;
        $sniff = (new \finfo(FILEINFO_MIME_TYPE))->file($tmpDisk->path($assembled));
        $okType = $isVideo ? (str_starts_with((string) $sniff, 'video/') || $sniff === 'application/octet-stream') : str_starts_with((string) $sniff, 'image/');
        if ($size > $limit || ! $okType) {
            $tmpDisk->delete($assembled);
            abort(422, $size > $limit ? 'That file is too large ('.round($size / 1048576).' MB).' : 'That file is not a photo or video.');
        }
        $in = fopen($tmpDisk->path($assembled), 'rb');
        try {
            Storage::writeStream($final, $in);
        } finally {
            is_resource($in) && fclose($in);
            $tmpDisk->delete($assembled);
        }

        $m = $i->media()->create(['room_key' => $d['room_key'] ?? null, 'item_key' => $d['item_key'] ?? null, 'kind' => $isVideo ? 'video' : 'photo',
            'path' => $final, 'mime_type' => $d['mime'], 'size_bytes' => $size, 'caption' => $d['caption'] ?? null, 'uploaded_by' => $request->user()->id]);

        return ['status' => 'done', 'media' => $m->present()];
    }

    public function deleteMedia(Request $request, int $id, InspectionMedia $media)
    {
        $i = $this->find($request, $id);
        $this->editable($request, $i);
        abort_unless($media->inspection_id === $i->id, 404);
        Storage::delete($media->path);
        $media->delete();

        return response()->noContent();
    }

    /** GET /inspection-media/{media} (signed URL) — streams with Range support so videos can be scrubbed. */
    public static function media(InspectionMedia $media)
    {
        return \App\Services\FileStore::serve($media->path, $media->mime_type);
    }

    /** POST /inspections/{id}/sign {role: agent|tenant1|tenant2, name, image: data:image/png;base64,…} */
    public function sign(Request $request, int $id)
    {
        $i = $this->find($request, $id);
        $this->editable($request, $i);
        $d = $request->validate(['role' => ['required', Rule::in(['agent', 'tenant1', 'tenant2'])], 'name' => ['required', 'string', 'max:120'],
            'image' => ['required', 'string', 'starts_with:data:image/png;base64,', 'max:2000000']]);
        $png = base64_decode(substr($d['image'], strlen('data:image/png;base64,')), true);
        abort_unless($png && str_starts_with($png, "\x89PNG"), 422, 'The signature image is not valid.');
        $path = 'inspections/'.$i->id.'/signature-'.$d['role'].'-'.Str::random(6).'.png';
        Storage::put($path, $png);
        $sigs = $i->signatures ?? [];
        if (! empty($sigs[$d['role']]['path'])) {
            Storage::delete($sigs[$d['role']]['path']);
        }
        $sigs[$d['role']] = ['path' => $path, 'name' => $d['name'], 'at' => now()->toIso8601String(), 'ip' => $request->ip(),
            'device' => mb_substr((string) $request->userAgent(), 0, 120), 'by_user' => $request->user()->id];
        $i->update(['signatures' => $sigs]);

        return $this->show($request, $id);
    }

    public static function signature(Inspection $inspection, string $role)
    {
        $path = $inspection->signatures[$role]['path'] ?? null;
        abort_unless($path, 404);

        return \App\Services\FileStore::serve($path, 'image/png');
    }

    /** POST /inspections/{id}/complete — locks the report once everything required is there. */
    public function complete(Request $request, int $id)
    {
        $i = $this->find($request, $id);
        $this->editable($request, $i);
        $missing = $this->svc->missing($i);
        abort_if($missing, 422, 'Before completing: '.implode('; ', $missing).'.');
        $i->update(['status' => 'completed', 'completed_at' => now(), 'completed_by' => $request->user()->id]);

        return $this->show($request, $id);
    }

    public function reopen(Request $request, int $id)
    {
        abort_unless($request->user()->hasRole('admin'), 403, 'Only an administrator can reopen a completed report.');
        $i = $this->find($request, $id);
        $i->update(['status' => 'draft', 'completed_at' => null, 'completed_by' => null]);

        return $this->show($request, $id);
    }

    public function destroy(Request $request, int $id)
    {
        $i = $this->find($request, $id);
        // Photos, videos and signatures stay on disk so the report can be restored from the Archive.
        \App\Services\Archiver::deleteOne($request, 'inspection', 'inspections', $i->id, $i->reference.($i->property_address ? ' — '.$i->property_address : ''));

        return response()->noContent();
    }
}
