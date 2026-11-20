<?php

namespace App\Platform\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Tenancy;
use Illuminate\Support\Facades\File;

/**
 * The marketing website (public/site/, from Claude Design) on the central domain, at clean addresses:
 * /pricing → site/pricing.html, /features/sales → site/features/sales.html. A <base href> keeps the page's
 * relative links and assets working. Also robots.txt and sitemap.xml for every host.
 */
class SiteController extends Controller
{
    public function page(string $path = 'index')
    {
        $path = trim($path, '/') ?: 'index';
        abort_unless(preg_match('#^[a-z0-9-]+(/[a-z0-9-]+)*$#', $path), 404);
        $root = public_path('site');
        $file = collect(["$root/$path.html", "$root/$path/index.html"])->first(fn ($f) => is_file($f));
        if (! $file) {
            return is_file("$root/404.html") ? response($this->withBase(File::get("$root/404.html"), '/site/'), 404) : abort(404);
        }
        $base = '/site/'.ltrim(str_replace('\\', '/', dirname(substr($file, strlen($root) + 1))), '.').'/';

        return response($this->withBase(File::get($file), preg_replace('#/+#', '/', $base)))->header('Cache-Control', 'public, max-age=300');
    }

    private function withBase(string $html, string $base): string
    {
        if (stripos($html, '<base ') !== false) {
            return $html;
        }

        return preg_replace('/<head([^>]*)>/i', '<head$1>'."\n  <base href=\"$base\">", $html, 1);
    }

    /** Agencies' workspaces are never indexed; the central site is (apart from sign-up, console and API). */
    public function robots(Tenancy $tenancy)
    {
        $central = config('platform.enabled') && ! $tenancy->active();
        $body = $central
            ? "User-agent: *\nDisallow: /platform/\nDisallow: /console/\nDisallow: /api/\nDisallow: /site/signup.html\nDisallow: /site/signin.html\n\nSitemap: https://".config('platform.central_domain')."/sitemap.xml\n"
            : (config('platform.enabled') ? "User-agent: *\nDisallow: /\n" : "User-agent: *\nDisallow:\n");

        return response($body, 200, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    public function sitemap()
    {
        $root = public_path('site');
        $host = 'https://'.config('platform.central_domain');
        $urls = collect(File::allFiles($root))->filter(fn ($f) => $f->getExtension() === 'html')
            ->map(fn ($f) => str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1)))
            ->reject(fn ($p) => in_array($p, ['404.html', '500.html', 'signup.html', 'signin.html'], true) || str_starts_with($p, 'assets/'))
            ->map(fn ($p) => $host.'/'.preg_replace(['#(^|/)index\.html$#', '#\.html$#'], ['$1', ''], $p))->sort()->values();
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n"
            .$urls->map(fn ($u) => '  <url><loc>'.e($u).'</loc></url>')->implode("\n")."\n</urlset>\n";

        return response($xml, 200, ['Content-Type' => 'application/xml']);
    }
}
