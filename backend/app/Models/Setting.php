<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Setting extends Model
{
    use \App\Models\Concerns\Audited;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['payprop_connected' => 'boolean', 'whatsapp_connected' => 'boolean', 'login_gradient' => 'array', 'client_messages' => 'array'];
    }

    /** The sign-in panel design used when nothing has been customised (the original charcoal → maroon). */
    public const DEFAULT_GRADIENT = ['type' => 'linear', 'angle' => 160, 'stops' => [
        ['color' => '#1c1a19', 'opacity' => 100, 'position' => 0],
        ['color' => '#3a1420', 'opacity' => 100, 'position' => 70],
    ]];

    /** Public branding: footer, sign-in page and email header. Safe to expose without signing in. */
    public function branding(): array
    {
        $p = $this->palette();

        return [
            'company_name' => $this->company_name,
            'system_name' => $this->system_name ?: config('platform.product_name', 'Morena CRM'),
            'version' => self::version(),
            'brand' => $p + ['custom' => (bool) $this->brand_color, 'white_text_contrast' => round(self::contrast($p['primary'], '#ffffff'), 2)],
            'logo_url' => url('/branding/logo').'?v='.substr(md5((string) $this->logo_path.$this->company_name), 0, 8),
            'icon_url' => url('/branding/icon').'?v='.substr(md5((string) $this->icon_path.$this->brand_color), 0, 8),
            'has_logo' => (bool) $this->logo_path,
            'has_icon' => (bool) $this->icon_path,
            'login' => [
                'gradient' => $this->login_gradient ?: ($this->brand_color
                    ? ['type' => 'linear', 'angle' => 160, 'stops' => [['color' => '#1c1a19', 'opacity' => 100, 'position' => 0], ['color' => $p['dark'], 'opacity' => 100, 'position' => 70]]]
                    : self::DEFAULT_GRADIENT),
                'image_url' => $this->login_bg_image ? url('/branding/login-image').'?v='.substr(md5($this->login_bg_image), 0, 8) : null,
                'headline' => $this->login_headline,
            ],
        ];
    }

    /** "1.4.0 (build 20261009-1200)" — the build stamp comes from the release zip's manifest. */
    public static function version(): array
    {
        $build = null;
        $manifest = base_path('release-manifest.txt');
        if (is_file($manifest) && ($first = (new \SplFileObject($manifest))->fgets()) && str_starts_with($first, '# ')) {
            $build = trim(substr($first, 2));
        }

        return ['number' => config('morena.version'), 'build' => $build];
    }

    public const DEFAULT_PALETTE = ['primary' => '#7a1528', 'dark' => '#561020', 'light' => '#c23552'];

    /**
     * The agency's colours: the chosen brand colour plus a darker (hover) and lighter (accents) shade worked out from it.
     * No colour chosen → Morena's maroon.
     */
    public function palette(): array
    {
        $hex = $this->brand_color;
        if (! $hex || ! preg_match('/^#[0-9a-f]{6}$/i', $hex)) {
            return self::DEFAULT_PALETTE;
        }
        [$h, $s, $l] = self::hsl($hex);

        return ['primary' => strtolower($hex), 'dark' => self::hex($h, $s, $l * 0.72), 'light' => self::hex($h, min(1, $s * 1.05), min(0.62, $l + 0.2))];
    }

    /** WCAG contrast ratio between two colours (white text on buttons should be ≥ 4.5). */
    public static function contrast(string $a, string $b): float
    {
        $lum = function (string $hex) {
            $c = array_map(fn ($v) => ($v /= 255) <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, sscanf(ltrim($hex, '#'), '%02x%02x%02x'));

            return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
        };
        [$x, $y] = [$lum($a), $lum($b)];

        return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
    }

    private static function hsl(string $hex): array
    {
        [$r, $g, $b] = array_map(fn ($v) => $v / 255, sscanf(ltrim($hex, '#'), '%02x%02x%02x'));
        $max = max($r, $g, $b);
        $min = min($r, $g, $b);
        $l = ($max + $min) / 2;
        if ($max === $min) {
            return [0, 0, $l];
        }
        $d = $max - $min;
        $s = $l > 0.5 ? $d / (2 - $max - $min) : $d / ($max + $min);
        $h = match ($max) {
            $r => ($g - $b) / $d + ($g < $b ? 6 : 0),
            $g => ($b - $r) / $d + 2,
            default => ($r - $g) / $d + 4,
        };

        return [$h / 6, $s, $l];
    }

    private static function hex(float $h, float $s, float $l): string
    {
        $f = function ($n) use ($h, $s, $l) {
            $k = fmod($n + $h * 12, 12);
            $a = $s * min($l, 1 - $l);

            return (int) round(255 * ($l - $a * max(-1, min($k - 3, 9 - $k, 1))));
        };

        return sprintf('#%02x%02x%02x', $f(0), $f(8), $f(4));
    }

    public static function current(): self
    {
        $s = static::query()->firstOrCreate(['id' => 1]);

        // A just-created row has no DB defaults loaded yet.
        return $s->wasRecentlyCreated ? $s->fresh() : $s;
    }
}
