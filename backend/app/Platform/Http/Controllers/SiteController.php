<?php

namespace App\Platform\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Site\Article;
use App\Platform\Site\Html;
use App\Platform\Site\Job;
use App\Platform\Tenancy;
use Illuminate\Support\Facades\File;
use Throwable;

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
        if (preg_match('#^(blog|help-centre|careers)/([a-z0-9-]+)$#', $path, $m)) {
            return $this->content($root, $m[1], $m[2]);
        }
        $file = collect(["$root/$path.html", "$root/$path/index.html"])->first(fn ($f) => is_file($f)) ?? $this->byCleanName($root, $path);
        if (! $file) {
            return $this->missing($root);
        }
        $base = '/site/'.ltrim(str_replace('\\', '/', dirname(substr($file, strlen($root) + 1))), '.').'/';

        return response($this->withBase(File::get($file), preg_replace('#/+#', '/', $base)))->header('Cache-Control', 'public, max-age=300');
    }

    private function missing(string $root)
    {
        return is_file("$root/404.html") ? response($this->withBase(File::get("$root/404.html"), '/site/'), 404) : abort(404);
    }

    /**
     * One post, help article or vacancy: the page itself plus what search engines and link previews read (title,
     * description, picture, structured data, and the text for anything that does not run scripts).
     */
    private function content(string $root, string $section, string $slug)
    {
        $host = 'https://'.config('platform.central_domain');
        $name = config('platform.product_name');
        if ($section === 'careers') {
            $row = SiteContentController::findJob($slug);
            if (! $row) {
                return $this->missing($root);
            }
            $path = '/careers/'.$row->slug;
            [$file, $title, $about, $image] = ['Job', $row->title, $row->summary ?: Html::text($row->body, 160), null];
            $data = ['@type' => 'JobPosting', 'title' => $row->title, 'description' => (string) $row->body, 'datePosted' => $row->created_at?->toDateString(), 'employmentType' => strtoupper(str_replace('-', '_', (string) $row->type)),
                'validThrough' => $row->closes_on?->toDateString(), 'hiringOrganization' => ['@type' => 'Organization', 'name' => $name, 'sameAs' => $host],
                'jobLocation' => ['@type' => 'Place', 'address' => ['@type' => 'PostalAddress', 'addressLocality' => $row->location, 'addressCountry' => 'ZA']]]
                + (stripos((string) $row->location, 'remote') !== false ? ['jobLocationType' => 'TELECOMMUTE', 'applicantLocationRequirements' => ['@type' => 'Country', 'name' => 'South Africa']] : []);
        } else {
            $row = SiteContentController::article($section === 'blog' ? 'blog' : 'help', $slug);
            if (! $row) {
                return $this->missing($root);
            }
            if ($row->slug !== $slug) {
                return redirect($row->path(), 301);
            }
            $path = $row->path();
            [$file, $title, $about, $image] = [$section === 'blog' ? 'BlogArticle' : 'HelpArticle', $row->seo_title ?: $row->title, $row->description(), $row->cover ? $host.$row->cover->url() : null];
            $data = ['@type' => $section === 'blog' ? 'BlogPosting' : 'TechArticle', 'headline' => $row->title, 'description' => $about, 'image' => $image, 'datePublished' => $row->published_at?->toIso8601String(), 'dateModified' => $row->updated_at?->toIso8601String(),
                'author' => ['@type' => 'Organization', 'name' => $row->author ?: $name], 'publisher' => ['@type' => 'Organization', 'name' => $name], 'mainEntityOfPage' => $host.$path];
        }
        $preview = SiteContentController::preview();
        $meta = '<title>'.e($title.' — '.$name).'</title>'."\n".'<meta name="description" content="'.e($about).'">'."\n".'<link rel="canonical" href="'.e($host.$path).'">'."\n"
            .'<meta property="og:type" content="article"><meta property="og:title" content="'.e($title).'"><meta property="og:description" content="'.e($about).'"><meta property="og:url" content="'.e($host.$path).'"><meta property="og:site_name" content="'.e($name).'">'
            .($image ? '<meta property="og:image" content="'.e($image).'"><meta name="twitter:card" content="summary_large_image">' : '').($preview ? '<meta name="robots" content="noindex">' : '')."\n"
            .'<script type="application/ld+json">'.json_encode(array_filter(['@context' => 'https://schema.org'] + $data), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).'</script>';
        $html = preg_replace('~<title>.*?</title>~s', '', File::get("$root/$file.html"), 1);
        $html = preg_replace_callback('~</head>~i', fn () => $meta."\n</head>", $html, 1);
        $html = preg_replace_callback('~</body>~i', fn () => '<noscript><article><h1>'.e($row->title).'</h1>'.$row->body.'</article></noscript>'."\n</body>", $html, 1);

        return response($this->withBase($html, '/site/'))->header('Cache-Control', $preview ? 'no-store, private' : 'public, max-age=60');
    }

    /** Pages that are parts, steps or system pages — not listed in the sitemap. */
    public const NOT_LISTED = ['SiteHeader', 'SiteFooter', 'SignUp', 'SignIn', 'ForgotWorkspace', 'CheckYourEmail', 'EmailVerified',
        'PaymentSuccess', 'PaymentFailed', 'PaymentCancelled', 'BillingReminders', 'BlogArticle', 'HelpArticle', 'Job', '404', '500'];

    /** "PropertyInsights.html" → "property-insights" */
    public static function cleanName(string $file): string
    {
        return strtolower(preg_replace('/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', '-', $file));
    }

    /** /pricing → Pricing.html, /property-insights or /propertyinsights → PropertyInsights.html (case and hyphens ignored). */
    private function byCleanName(string $root, string $path): ?string
    {
        if (str_contains($path, '/')) {
            return null;
        }
        $want = str_replace('-', '', $path);
        foreach (glob($root.'/*.html') ?: [] as $f) {
            $name = pathinfo($f, PATHINFO_FILENAME);
            if (strtolower($name) === $want && ! in_array($name, ['SiteHeader', 'SiteFooter'], true)) {
                return $f;
            }
        }

        return null;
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
            ? "User-agent: *\nDisallow: /platform/\nDisallow: /console/\nDisallow: /api/\nDisallow: /sign-up\nDisallow: /sign-in\nDisallow: /site/SignUp.html\nDisallow: /site/SignIn.html\n\nSitemap: https://".config('platform.central_domain')."/sitemap.xml\n"
            : (config('platform.enabled') ? "User-agent: *\nDisallow: /\n" : "User-agent: *\nDisallow:\n");

        return response($body, 200, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    public function sitemap()
    {
        $root = public_path('site');
        $host = 'https://'.config('platform.central_domain');
        $urls = collect(glob($root.'/*.html') ?: [])->map(fn ($f) => pathinfo($f, PATHINFO_FILENAME))
            ->reject(fn ($n) => in_array($n, self::NOT_LISTED, true))
            ->map(fn ($n) => $host.'/'.($n === 'index' ? '' : self::cleanName($n)))->sort()->values();
        try {
            $urls = $urls->concat(Article::live()->orderBy('area')->orderBy('id')->get(['id', 'area', 'slug'])->map(fn ($a) => $host.$a->path()))->concat(Job::live()->pluck('slug')->map(fn ($s) => $host.'/careers/'.$s));
        } catch (Throwable $e) {
            report($e); // the pages themselves are still listed
        }
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n"
            .$urls->map(fn ($u) => '  <url><loc>'.e($u).'</loc></url>')->implode("\n")."\n</urlset>\n";

        return response($xml, 200, ['Content-Type' => 'application/xml']);
    }
}
