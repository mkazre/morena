<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/** System name, version, and the sign-in page panel (gradient + background image). */
class BrandingController extends Controller
{
    /** GET /api/v1/branding — public: the sign-in page needs it before anyone is signed in. */
    public function show()
    {
        return Setting::current()->branding();
    }

    /** PUT /api/v1/settings/branding (admin) */
    public function update(Request $request)
    {
        $data = $request->validate([
            'system_name' => ['sometimes', 'string', 'max:80'],
            'brand_color' => ['sometimes', 'nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'login_headline' => ['nullable', 'string', 'max:200'],
            'login_gradient' => ['sometimes', 'nullable', 'array'],
            'login_gradient.type' => ['required_with:login_gradient', Rule::in(['linear', 'radial'])],
            'login_gradient.angle' => ['nullable', 'integer', 'between:0,360'],
            'login_gradient.stops' => ['required_with:login_gradient', 'array', 'min:1', 'max:10'],
            'login_gradient.stops.*.color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'login_gradient.stops.*.opacity' => ['required', 'integer', 'between:0,100'],
            'login_gradient.stops.*.position' => ['nullable', 'integer', 'between:0,100'],
        ], ['login_gradient.stops.*.color.regex' => 'Colours must look like #7a1528.']);
        if (array_key_exists('login_gradient', $data) && $data['login_gradient']) {
            $g = $data['login_gradient'];
            $data['login_gradient'] = [
                'type' => $g['type'], 'angle' => (int) ($g['angle'] ?? 160),
                'stops' => array_values(array_map(fn ($s) => ['color' => strtolower($s['color']), 'opacity' => (int) $s['opacity'],
                    'position' => isset($s['position']) ? (int) $s['position'] : null], $g['stops'])),
            ];
        }
        if (array_key_exists('brand_color', $data)) {
            $data['brand_color'] = $data['brand_color'] ? strtolower($data['brand_color']) : null;
        }
        Setting::current()->update($data);

        return Setting::current()->branding();
    }

    private const FILES = ['logo' => 'logo_path', 'icon' => 'icon_path'];

    /** POST /api/v1/settings/brand-files/{logo|icon} (admin). Logo: png/svg/webp/jpg, max 2 MB. Icon: square png, max 1 MB. */
    public function uploadFile(Request $request, string $kind)
    {
        abort_unless(isset(self::FILES[$kind]), 404);
        $request->validate(['file' => ['required', 'file', ...($kind === 'logo'
            ? ['mimes:png,jpg,jpeg,webp,svg', 'max:2048']
            : ['mimes:png', 'max:1024', 'dimensions:min_width=180,min_height=180,ratio=1'])]],
            ['file.dimensions' => 'The app icon must be a square PNG (512 × 512 pixels is best).']);
        $file = $request->file('file');
        if (strtolower($file->getClientOriginalExtension()) === 'svg' || $file->getMimeType() === 'image/svg+xml') {
            // SVGs can carry scripts: only plain drawings are accepted.
            $svg = (string) file_get_contents($file->getRealPath());
            abort_if((bool) preg_match('/<script|\son\w+\s*=|javascript:|<foreignObject|<iframe|<embed|<object/i', $svg), 422, 'This SVG contains scripts. Save it as a plain SVG or PNG.');
        }
        $s = Setting::current();
        $col = self::FILES[$kind];
        $path = $file->store('branding');
        if ($s->{$col}) {
            Storage::delete($s->{$col});
        }
        $s->update([$col => $path]);

        return $s->branding();
    }

    public function deleteFile(string $kind)
    {
        abort_unless(isset(self::FILES[$kind]), 404);
        $s = Setting::current();
        $col = self::FILES[$kind];
        if ($s->{$col}) {
            Storage::delete($s->{$col});
            $s->update([$col => null]);
        }

        return $s->branding();
    }

    /**
     * Branding files are re-checked on every page load ("no-cache" + ETag): unchanged → a tiny 304, and a new colour
     * or logo shows on the very next page.
     */
    private static function etag(Setting $s): string
    {
        return '"'.md5(implode('|', [$s->brand_color, $s->logo_path, $s->icon_path, $s->company_name, $s->system_name, (int) config('platform.enabled'), config('morena.version'),
            // a new logo or icon file on the server shows straight away
            @filemtime(public_path('assets/logo.png')), @filemtime(public_path('assets/icons/icon-192.png'))])).'"';
    }

    private static function unchanged(Setting $s): bool
    {
        return in_array(self::etag($s), array_map('trim', explode(',', (string) request()->header('If-None-Match'))), true);
    }

    /**
     * GET /branding/theme.css — loaded in the <head> of every page, so pages draw in the agency's colours straight
     * away. "html:root" outranks ui.css's ":root", whichever loads last.
     */
    public static function theme()
    {
        $s = Setting::current();
        if (self::unchanged($s)) {
            return response('', 304, ['Cache-Control' => 'no-cache', 'ETag' => self::etag($s)]);
        }
        $p = $s->palette();
        $css = $s->brand_color
            ? 'html:root{--maroon:'.$p['primary'].';--maroon-dark:'.$p['dark'].';--maroon-light:'.$p['light'].'}'
            : '/* default colours */';

        return response($css, 200, ['Content-Type' => 'text/css; charset=utf-8', 'Cache-Control' => 'no-cache', 'ETag' => self::etag($s)]);
    }

    /** GET /branding/logo — the agency's logo; Morena's on the single-company CRM; otherwise a wordmark of the name. */
    public static function logo()
    {
        $s = Setting::current();
        if (self::unchanged($s)) {
            return response('', 304, ['Cache-Control' => 'no-cache', 'ETag' => self::etag($s)]);
        }
        if ($s->logo_path) {
            return \App\Services\FileStore::serve($s->logo_path, null, null, true, ['Cache-Control' => 'no-cache', 'ETag' => self::etag($s)]);
        }
        if (! config('platform.enabled')) {
            return response()->file(public_path('assets/logo.png'), ['Cache-Control' => 'no-cache', 'ETag' => self::etag($s)]);
        }
        $name = e(mb_strimwidth((string) $s->company_name, 0, 28, '…'));
        $w = max(120, (int) (mb_strlen((string) $s->company_name) * 14) + 8);
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="'.$w.'" height="40" viewBox="0 0 '.$w.' 40"><text x="0" y="28" font-family="Plus Jakarta Sans,Segoe UI,Arial,sans-serif" font-size="24" font-weight="800" fill="#1c1a19">'.$name.'</text></svg>';

        return response($svg, 200, ['Content-Type' => 'image/svg+xml', 'Cache-Control' => 'no-cache', 'ETag' => self::etag($s)]);
    }

    /** GET /branding/icon — app icon / favicon: the agency's, Morena's, or its initial on the brand colour. */
    public static function icon()
    {
        $s = Setting::current();
        if (self::unchanged($s)) {
            return response('', 304, ['Cache-Control' => 'no-cache', 'ETag' => self::etag($s)]);
        }
        if ($s->icon_path) {
            return \App\Services\FileStore::serve($s->icon_path, 'image/png', null, true, ['Cache-Control' => 'no-cache', 'ETag' => self::etag($s)]);
        }
        if (! config('platform.enabled')) {
            return response()->file(public_path('assets/icons/icon-192.png'), ['Cache-Control' => 'no-cache', 'ETag' => self::etag($s)]);
        }
        $initial = e(mb_strtoupper(mb_substr(trim((string) $s->company_name) ?: 'C', 0, 1)));
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="512" height="512" viewBox="0 0 512 512"><rect width="512" height="512" rx="112" fill="'.$s->palette()['primary'].'"/>'
            .'<text x="256" y="345" text-anchor="middle" font-family="Plus Jakarta Sans,Segoe UI,Arial,sans-serif" font-size="280" font-weight="800" fill="#fff">'.$initial.'</text></svg>';

        return response($svg, 200, ['Content-Type' => 'image/svg+xml', 'Cache-Control' => 'no-cache', 'ETag' => self::etag($s)]);
    }

    /** GET /branding/manifest.webmanifest — the installable app carries the agency's name, colour and icon. */
    public static function manifest()
    {
        $s = Setting::current();
        if (self::unchanged($s)) {
            return response('', 304, ['Cache-Control' => 'no-cache', 'ETag' => self::etag($s)]);
        }
        $m = json_decode((string) file_get_contents(public_path('manifest.webmanifest')), true) ?: [];
        $m['theme_color'] = $s->palette()['primary'];
        if (config('platform.enabled') || $s->icon_path) {
            $m['name'] = $s->company_name.' — '.($s->system_name ?: config('platform.product_name'));
            $m['short_name'] = mb_strimwidth((string) $s->company_name, 0, 12, '');
            $m['description'] = 'Sales, people, documents, training and finance for '.$s->company_name.'.';
            $type = $s->icon_path ? 'image/png' : 'image/svg+xml';
            $m['icons'] = [['src' => '/branding/icon?s=192', 'sizes' => '192x192', 'type' => $type], ['src' => '/branding/icon?s=512', 'sizes' => '512x512', 'type' => $type],
                ['src' => '/branding/icon?s=512', 'sizes' => '512x512', 'type' => $type, 'purpose' => 'maskable']];
            foreach ($m['shortcuts'] ?? [] as $i => $sc) {
                $m['shortcuts'][$i]['icons'] = [['src' => '/branding/icon?s=192', 'sizes' => '192x192']];
            }
        }

        return response()->json($m, 200, ['Content-Type' => 'application/manifest+json', 'Cache-Control' => 'no-cache', 'ETag' => self::etag($s)]);
    }

    /** POST /api/v1/settings/login-image (admin) — jpg/png/webp, max 5 MB. Replaces the previous image. */
    public function uploadImage(Request $request)
    {
        $request->validate(['image' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120']]);
        $s = Setting::current();
        $path = $request->file('image')->store('branding');
        if ($s->login_bg_image) {
            Storage::delete($s->login_bg_image);
        }
        $s->update(['login_bg_image' => $path]);

        return $s->branding();
    }

    public function deleteImage()
    {
        $s = Setting::current();
        if ($s->login_bg_image) {
            Storage::delete($s->login_bg_image);
            $s->update(['login_bg_image' => null]);
        }

        return $s->branding();
    }

    /** GET /branding/login-image — served by Laravel so it works even where storage symlinks are blocked. */
    public static function image()
    {
        $path = Setting::current()->login_bg_image;
        abort_unless($path, 404);

        return \App\Services\FileStore::serve($path, null, null, true, ['Cache-Control' => 'public, max-age=604800']);
    }
}
