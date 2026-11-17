<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AgentCard;
use App\Models\Lead;
use App\Models\Setting;
use App\Models\Staff;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * Digital business cards — staff edit their own (cards/me); admins can edit anyone's (cards/{staffId}) and set the
 * company details every card shows (website, office number, address).
 */
class AgentCardController extends Controller
{
    private const RESERVED = ['me', 'admin', 'api', 'card', 'cards', 'new', 'edit', 'settings', 'morena', 'photo'];

    private function card(Request $request, string $who): AgentCard
    {
        if ($who === 'me') {
            $staff = $request->user()->staff;
            abort_unless($staff, 422, 'Your login is not linked to a staff profile yet — ask an admin to add you in the Staff Directory.');
        } else {
            abort_unless(ctype_digit($who) && $request->user()->hasRole('admin'), 403);
            $staff = Staff::findOrFail((int) $who);
        }

        return AgentCard::forStaff($staff)->load('staff.user', 'staff.branch', 'staff.certification');
    }

    /** GET /cards/{me|staffId} */
    public function show(Request $request, string $who)
    {
        return $this->payload($this->card($request, $who));
    }

    /** PUT /cards/{me|staffId} */
    public function update(Request $request, string $who)
    {
        $card = $this->card($request, $who);
        // People type "linkedin.com/in/me" — add the https:// for them.
        $fix = fn ($v) => is_string($v) && trim($v) !== '' && ! preg_match('#^https?://#i', trim($v)) ? 'https://'.trim($v) : $v;
        $request->merge([
            'website' => $fix($request->input('website')),
            'video_url' => $fix($request->input('video_url')),
            'socials' => collect((array) $request->input('socials', []))->map($fix)->all(),
            'slug' => $request->has('slug') ? strtolower(trim((string) $request->input('slug'))) : null,
        ]);
        $list = ['nullable', 'array', 'max:15'];
        $data = $request->validate([
            'slug' => ['sometimes', 'nullable', 'string', 'min:3', 'max:60', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/', Rule::notIn(self::RESERVED),
                Rule::unique('agent_cards', 'slug')->ignore($card->id)],
            'published' => ['sometimes', 'boolean'],
            'job_title' => ['nullable', 'string', 'max:120'],
            'headline' => ['nullable', 'string', 'max:160'],
            'bio' => ['nullable', 'string', 'max:3000'],
            'phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9 +()\-]{7,30}$/'],
            'whatsapp' => ['nullable', 'string', 'max:30', 'regex:/^[0-9 +()\-]{7,30}$/'],
            'email' => ['nullable', 'email', 'max:255'],
            'office_phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9 +()\-]{7,30}$/'],
            'website' => ['nullable', 'url', 'max:255'],
            'socials' => ['nullable', 'array'],
            'socials.*' => ['nullable', 'url', 'max:255'],
            'ppra_number' => ['nullable', 'string', 'max:40'],
            'languages' => $list, 'languages.*' => ['nullable', 'string', 'max:40'],
            'areas' => $list, 'areas.*' => ['nullable', 'string', 'max:60'],
            'specialities' => $list, 'specialities.*' => ['nullable', 'string', 'max:60'],
            'testimonials' => ['nullable', 'array', 'max:12'],
            'testimonials.*.name' => ['nullable', 'string', 'max:80'],
            'testimonials.*.role' => ['nullable', 'string', 'max:80'],
            'testimonials.*.text' => ['nullable', 'string', 'max:600'],
            'testimonials.*.rating' => ['nullable', 'integer', 'between:1,5'],
            'video_url' => ['nullable', 'url', 'max:255', 'regex:#^https://(www\.)?(youtube\.com|youtu\.be|m\.youtube\.com|vimeo\.com)/#i'],
            'theme' => ['sometimes', Rule::in(array_keys(AgentCard::THEMES))],
            'accent' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'show_listings' => ['sometimes', 'boolean'],
            'whatsapp_greeting' => ['nullable', 'string', 'max:200'],
        ], [
            'slug.regex' => 'The link may only use lowercase letters, numbers and dashes, e.g. thandi-mokoena.',
            'slug.unique' => 'Someone already uses that link — try adding your surname or a number.',
            'slug.not_in' => 'That link is reserved — please choose another.',
            'video_url.regex' => 'Use a YouTube or Vimeo link for the intro video.',
            '*.regex' => 'Enter a valid phone number, e.g. 082 123 4567.',
            'socials.*.url' => 'Enter the full web address of your profile.',
        ]);
        if (array_key_exists('slug', $data) && ! $data['slug']) {
            unset($data['slug']);
        }
        foreach (['languages', 'areas', 'specialities'] as $k) {
            if (array_key_exists($k, $data)) {
                $data[$k] = array_values(array_unique(array_filter(array_map(fn ($v) => trim((string) $v), $data[$k] ?? []))));
            }
        }
        if (array_key_exists('socials', $data)) {
            $data['socials'] = collect($data['socials'] ?? [])->only(array_keys(AgentCard::SOCIALS))->filter()->all();
        }
        if (array_key_exists('testimonials', $data)) {
            $data['testimonials'] = array_values(array_filter(array_map(fn ($t) => ['name' => trim($t['name'] ?? ''), 'role' => trim($t['role'] ?? ''),
                'text' => trim($t['text'] ?? ''), 'rating' => (int) ($t['rating'] ?? 5) ?: 5], $data['testimonials'] ?? []), fn ($t) => $t['text'] !== ''));
        }
        if (isset($data['accent'])) {
            $data['accent'] = strtolower($data['accent']);
        }
        $card->update($data);

        return $this->payload($card->fresh()->load('staff.user', 'staff.branch', 'staff.certification'));
    }

    /** POST /cards/{who}/photo (image) — resized to a sharp 800px JPEG; replaces the previous photo. */
    public function photo(Request $request, string $who)
    {
        $card = $this->card($request, $who);
        $request->validate(['photo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:8192']]);
        $file = $request->file('photo');
        $jpeg = self::resized($file->getRealPath(), 800);
        $path = 'agent-cards/'.$card->staff_id.'-'.bin2hex(random_bytes(6)).($jpeg !== null ? '.jpg' : '.'.$file->extension());
        Storage::put($path, $jpeg ?? file_get_contents($file->getRealPath()));
        $old = $card->photo_path;
        $card->update(['photo_path' => $path]);
        if ($old) {
            rescue(fn () => Storage::delete($old), report: false);
        }

        return $this->payload($card->fresh()->load('staff.user', 'staff.branch', 'staff.certification'));
    }

    public function deletePhoto(Request $request, string $who)
    {
        $card = $this->card($request, $who);
        if ($card->photo_path) {
            rescue(fn () => Storage::delete($card->photo_path), report: false);
            $card->update(['photo_path' => null]);
        }

        return $this->payload($card->fresh()->load('staff.user', 'staff.branch', 'staff.certification'));
    }

    /** Square-ish portrait: fit within $max px, keep orientation from EXIF, re-encode as JPEG (null without GD). */
    public static function resized(string $file, int $max): ?string
    {
        if (! function_exists('imagecreatefromstring') || ! ($img = @imagecreatefromstring((string) file_get_contents($file)))) {
            return null;
        }
        if (function_exists('exif_read_data') && ($exif = @exif_read_data($file)) && ! empty($exif['Orientation'])) {
            $img = match ((int) $exif['Orientation']) { 3 => imagerotate($img, 180, 0), 6 => imagerotate($img, -90, 0), 8 => imagerotate($img, 90, 0), default => $img };
        }
        [$w, $h] = [imagesx($img), imagesy($img)];
        $scale = min(1, $max / max($w, $h));
        $out = imagecreatetruecolor(max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale)));
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255)); // transparent PNGs get a white background
        imagecopyresampled($out, $img, 0, 0, 0, 0, imagesx($out), imagesy($out), $w, $h);
        ob_start();
        imagejpeg($out, null, 86);

        return ob_get_clean() ?: null;
    }

    /** GET /cards — every staff member's card (admin), with 30-day stats. */
    public function index(Request $request)
    {
        $staff = Staff::with('user', 'branch')->active()->whereHas('user')->get()->sortBy(fn ($s) => $s->user->name);
        $cards = AgentCard::whereIn('staff_id', $staff->pluck('id'))->get()->keyBy('staff_id');

        return [
            'company' => $this->company(),
            'cards' => $staff->values()->map(function ($s) use ($cards) {
                $c = $cards->get($s->id);
                $sum = $c?->summary(30);

                return ['staff_id' => $s->id, 'name' => $s->user->name, 'title' => $s->role_title, 'branch' => $s->branch?->name,
                    'department' => $s->department, 'has_card' => (bool) $c, 'published' => (bool) $c?->published, 'url' => $c?->url(),
                    'photo_url' => $c?->photoUrl(), 'views' => $sum['totals']['view'] ?? 0, 'leads' => $sum['totals']['lead'] ?? 0,
                    'saves' => $sum['totals']['save'] ?? 0, 'complete' => $c ? $this->completeness($c)['percent'] : 0];
            }),
        ];
    }

    /** PUT /cards-company (admin) — company details shown on every card. */
    public function updateCompany(Request $request)
    {
        $request->merge(['company_website' => ($w = trim((string) $request->input('company_website'))) !== '' && ! preg_match('#^https?://#i', $w) ? 'https://'.$w : ($w ?: null)]);
        $data = $request->validate([
            'company_website' => ['nullable', 'url', 'max:255'],
            'company_phone' => ['nullable', 'string', 'max:30'],
            'company_email' => ['nullable', 'email', 'max:255'],
            'company_address' => ['nullable', 'string', 'max:255'],
        ]);
        Setting::current()->update($data);

        return $this->company();
    }

    private function company(): array
    {
        $s = Setting::current();

        return ['company_name' => $s->company_name, 'company_website' => $s->company_website, 'company_phone' => $s->company_phone,
            'company_email' => $s->company_email, 'company_address' => $s->company_address];
    }

    /** Profile-strength meter: what's filled in, and the next thing to add. */
    private function completeness(AgentCard $c): array
    {
        $r = $c->resolved();
        $checks = [
            'photo' => [(bool) $c->photo_path, 'Add a professional photo'],
            'headline' => [(bool) $c->headline, 'Write a one-line headline'],
            'bio' => [mb_strlen((string) $c->bio) >= 80, 'Tell clients about yourself (a few sentences)'],
            'phone' => [(bool) $r['phone'], 'Add your cell number'],
            'ppra' => [(bool) $r['ppra_number'], 'Add your PPRA / FFC number'],
            'areas' => [count($r['areas']) > 0, 'List the areas you serve'],
            'socials' => [count($r['socials']) > 0, 'Link at least one social profile'],
            'testimonials' => [count($r['testimonials']) > 0, 'Add a client testimonial'],
        ];
        $done = count(array_filter($checks, fn ($x) => $x[0]));

        return ['percent' => (int) round($done / count($checks) * 100), 'next' => collect($checks)->first(fn ($x) => ! $x[0])[1] ?? null];
    }

    private function payload(AgentCard $card): array
    {
        $recent = Lead::where('assigned_agent_id', $card->staff_id)->where('source', 'business_card')->latest()->take(8)->get()
            ->map(fn ($l) => ['id' => $l->id, 'name' => $l->name, 'phone' => $l->phone, 'email' => $l->email, 'interest' => $l->interest_description,
                'status' => $l->status, 'created_at' => $l->created_at?->toIso8601String()]);

        return [
            'staff_id' => $card->staff_id,
            'url' => $card->url(),
            'vcard_url' => url('/card/'.$card->slug.'/contact.vcf'),
            'card' => [
                'slug' => $card->slug, 'published' => $card->published, 'job_title' => $card->job_title, 'headline' => $card->headline, 'bio' => $card->bio,
                'phone' => $card->phone, 'whatsapp' => $card->whatsapp, 'email' => $card->email, 'office_phone' => $card->office_phone,
                'website' => $card->website, 'socials' => (object) ($card->socials ?? []), 'ppra_number' => $card->ppra_number,
                'languages' => $card->languages ?? [], 'areas' => $card->areas ?? [], 'specialities' => $card->specialities ?? [],
                'testimonials' => $card->testimonials ?? [], 'video_url' => $card->video_url, 'theme' => $card->theme, 'accent' => $card->accent,
                'show_listings' => $card->show_listings, 'whatsapp_greeting' => $card->whatsapp_greeting,
            ],
            'resolved' => $card->resolved(),
            'live' => $card->isLive(),
            'completeness' => $this->completeness($card),
            'stats' => $card->summary(30),
            'recent_leads' => $recent,
            'themes' => AgentCard::THEMES,
            'socials' => AgentCard::SOCIALS,
        ];
    }
}
