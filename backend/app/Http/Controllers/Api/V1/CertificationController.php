<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Certification;
use App\Models\Staff;
use App\Models\StaffCertificate;
use App\Services\FileStore;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/** FFC (Fidelity Fund Certificate) per agent, plus training certificates: CPD (points count to the yearly target) and non-CPD. */
class CertificationController extends Controller
{
    public function index()
    {
        $rows = Certification::with('staff.user')->whereHas('staff', fn ($s) => $s->where('status', '!=', 'terminated'))->get()
            ->sortBy('staff.user.name')->values();
        $certs = StaffCertificate::whereIn('staff_id', $rows->pluck('staff_id'))->orderByDesc('completed_on')->get()->groupBy('staff_id');

        return ['data' => $rows->map(fn (Certification $c) => [
            'id' => $c->id,
            'staff_id' => $c->staff_id,
            'name' => $c->staff->user->name,
            'ffc_number' => $c->ffc_number,
            'ffc_expiry' => $c->ffc_expiry?->toDateString(),
            'cpd_points' => $c->cpd_points,
            'cpd_target' => $c->cpd_target,
            'status' => self::status($c),
            'certificates' => ($certs[$c->staff_id] ?? collect())->map(fn ($x) => $this->present($x))->values(),
        ])];
    }

    /** PUT /certifications/{staff} {ffc_number, ffc_expiry, cpd_target} */
    public function update(Request $request, Staff $staff)
    {
        $d = $request->validate(['ffc_number' => ['nullable', 'string', 'max:50'], 'ffc_expiry' => ['nullable', 'date'], 'cpd_target' => ['nullable', 'integer', 'between:0,100']]);
        $c = Certification::firstOrCreate(['staff_id' => $staff->id], ['status' => 'pending']);
        $c->update(array_filter($d, fn ($v, $k) => $k !== 'cpd_target' || $v !== null, ARRAY_FILTER_USE_BOTH));
        $staff->update(collect($d)->only(['ffc_number', 'ffc_expiry'])->all());

        return ['ok' => true];
    }

    /** POST /certificates (multipart) {staff_id, title, provider, type, points, completed_on, expires_on, notes, file} */
    public function store(Request $request, FileStore $files)
    {
        $d = $this->validated($request);
        $cert = new StaffCertificate($d + ['created_by' => $request->user()->id]);
        $this->withFile($request, $cert, $files);
        $cert->save();
        self::recount($cert->staff_id);

        return $this->present($cert);
    }

    public function updateCertificate(Request $request, StaffCertificate $certificate, FileStore $files)
    {
        $certificate->fill($this->validated($request, true));
        $this->withFile($request, $certificate, $files);
        $certificate->save();
        self::recount($certificate->staff_id);

        return $this->present($certificate);
    }

    public function destroy(Request $request, StaffCertificate $certificate)
    {
        $staffId = $certificate->staff_id;
        \App\Services\Archiver::deleteOne($request, 'certificate', 'staff_certificates', $certificate->id, $certificate->title);
        self::recount($staffId);

        return response()->noContent();
    }

    public function download(StaffCertificate $certificate, FileStore $files)
    {
        abort_unless($certificate->file_path, 404, 'No file uploaded for this certificate.');

        return $files->download($certificate->file_path, $certificate->file_name ?: $certificate->title, request()->boolean('inline'));
    }

    /** CPD points this year = sum of this year's CPD certificates (when any are captured). */
    public static function recount(int $staffId): void
    {
        $sum = StaffCertificate::where('staff_id', $staffId)->where('type', 'cpd')->whereYear('completed_on', now()->year)->sum('points');
        Certification::firstOrCreate(['staff_id' => $staffId], ['status' => 'pending'])->update(['cpd_points' => (int) round($sum)]);
    }

    /** Derived from the record so it never goes stale: no FFC → pending, FFC expired or CPD short → behind. */
    public static function status(Certification $c): string
    {
        if (! $c->ffc_number) {
            return 'pending';
        }
        if (($c->ffc_expiry && $c->ffc_expiry->isPast()) || $c->cpd_points < $c->cpd_target * 0.75) {
            return 'behind';
        }

        return 'compliant';
    }

    private function validated(Request $request, bool $partial = false): array
    {
        $r = $partial ? 'sometimes' : 'required';
        $d = $request->validate([
            'staff_id' => [$r, 'exists:staff,id'], 'title' => [$r, 'string', 'max:255'], 'provider' => ['nullable', 'string', 'max:255'],
            'type' => [$r, Rule::in(['cpd', 'non_cpd'])], 'points' => ['nullable', 'numeric', 'between:0,100'],
            'completed_on' => [$r, 'date', 'before_or_equal:today'], 'expires_on' => ['nullable', 'date'], 'notes' => ['nullable', 'string', 'max:500'],
            'file' => ['nullable', 'file', 'mimes:'.FileStore::ALLOWED_MIMES, 'max:'.FileStore::MAX_KB],
        ]);
        unset($d['file']);
        if (($d['type'] ?? null) === 'non_cpd') {
            $d['points'] = 0;
        }
        $d['points'] ??= $partial ? null : 0;

        return array_filter($d, fn ($v, $k) => ! ($partial && $k === 'points' && $v === null), ARRAY_FILTER_USE_BOTH);
    }

    private function withFile(Request $request, StaffCertificate $cert, FileStore $files): void
    {
        if ($request->hasFile('file')) {
            $cert->file_path = $files->put($request->file('file'), 'certificates');
            $cert->file_name = $request->file('file')->getClientOriginalName();
        }
    }

    private function present(StaffCertificate $x): array
    {
        return ['id' => $x->id, 'staff_id' => $x->staff_id, 'title' => $x->title, 'provider' => $x->provider, 'type' => $x->type,
            'type_label' => $x->type === 'cpd' ? 'CPD' : 'Non-CPD', 'points' => $x->points, 'completed_on' => $x->completed_on?->toDateString(),
            'expires_on' => $x->expires_on?->toDateString(), 'notes' => $x->notes, 'has_file' => (bool) $x->file_path,
            'download_url' => $x->file_path ? '/api/v1/certificates/'.$x->id.'/download' : null];
    }
}
