<?php

namespace App\Platform\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Mail\PlatformMessage;
use App\Platform\Site\Application;
use App\Platform\Site\Article;
use App\Platform\Site\Category;
use App\Platform\Site\Incident;
use App\Platform\Site\Job;
use App\Platform\Site\Media;
use App\Services\FileStore;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/** What the website shows from the console: blog, help centre, careers, status page, and the pictures in them. */
class SiteContentController extends Controller
{
    /** Our people may look at something before it is published (?preview=1 while signed in to the console). */
    public static function preview(): bool
    {
        return request()->boolean('preview') && (bool) Auth::guard('platform')->user()?->is_active;
    }

    /** One view per visitor per day. */
    private function seen($row, string $what): void
    {
        if (self::preview()) {
            return;
        }
        $key = 'site-view:'.$what.':'.$row->id.':'.hash('sha256', request()->ip().'|'.request()->userAgent().'|'.now()->toDateString());
        rescue(fn () => Cache::add($key, 1, 86400) && DB::connection('central')->table($row->getTable())->where('id', $row->id)->increment('views'), null, false);
    }

    private function card(Article $a): array
    {
        return $a->only(['title', 'slug', 'excerpt', 'author']) + ['path' => $a->path(), 'category' => $a->category?->name, 'category_slug' => $a->category?->slug, 'date' => $a->published_at?->toIso8601String(), 'minutes' => $a->minutes(),
            'cover' => $a->cover?->url(), 'cover_alt' => (string) $a->cover?->alt, 'featured' => $a->featured];
    }

    /** A live article, or one seen before publishing; an old address answers with where it is now. */
    public static function article(string $area, string $slug): ?Article
    {
        $base = fn () => Article::with(['category', 'cover'])->where('area', $area)->when(! self::preview(), fn ($q) => $q->live());

        return $base()->where('slug', $slug)->first() ?? $base()->whereJsonContains('old_slugs', $slug)->latest('id')->first();
    }

    public function blog()
    {
        $posts = Article::with(['category', 'cover'])->where('area', 'blog')->live()->latest('published_at')->latest('id')->limit(300)->get();
        $used = $posts->pluck('category_id')->unique();

        return ['posts' => $posts->map(fn ($a) => $this->card($a)), 'categories' => Category::where('area', 'blog')->whereIn('id', $used)->orderBy('sort')->get(['name', 'slug', 'description'])];
    }

    public function post(string $slug)
    {
        $a = self::article('blog', $slug);
        abort_unless($a, 404, 'This post is no longer here.');
        $this->seen($a, 'a');
        $more = Article::with(['category', 'cover'])->where('area', 'blog')->live()->where('id', '!=', $a->id)->orderByRaw('case when category_id = ? then 0 else 1 end', [$a->category_id ?? 0])->latest('published_at')->limit(3)->get();

        return ['post' => $this->card($a) + ['body' => $a->body, 'draft' => $a->state() !== 'published'], 'more' => $more->map(fn ($x) => $this->card($x))];
    }

    public function help()
    {
        $topics = Category::where('area', 'help')->orderBy('sort')->get();
        $articles = Article::where('area', 'help')->live()->orderBy('sort')->orderBy('id')->get(['id', 'title', 'slug', 'excerpt', 'category_id', 'body', 'area']);

        return ['topics' => $topics->map(fn ($c) => $c->only(['name', 'slug', 'description']) + ['articles' => $articles->where('category_id', $c->id)->values()
            ->map(fn ($a) => $a->only(['title', 'slug', 'excerpt']) + ['path' => $a->path(), 'words' => mb_strtolower(\App\Platform\Site\Html::text($a->body))])])->filter(fn ($c) => count($c['articles']))->values()];
    }

    public function helpArticle(string $slug)
    {
        $a = self::article('help', $slug);
        abort_unless($a, 404, 'This article is no longer here.');
        $this->seen($a, 'a');
        $more = Article::where('area', 'help')->live()->where('category_id', $a->category_id)->where('id', '!=', $a->id)->orderBy('sort')->limit(12)->get();

        return ['article' => $this->card($a) + ['body' => $a->body, 'draft' => $a->state() !== 'published', 'updated' => $a->updated_at?->toIso8601String()],
            'more' => $more->map(fn ($x) => ['title' => $x->title, 'path' => $x->path()])];
    }

    public function helpful(Request $request, string $slug)
    {
        $d = $request->validate(['helpful' => ['required', 'boolean']]);
        $a = Article::where('area', 'help')->live()->where('slug', $slug)->firstOrFail();
        if (Cache::add('site-helpful:'.$a->id.':'.hash('sha256', $request->ip().'|'.$request->userAgent()), 1, 86400)) {
            DB::connection('central')->table('site_articles')->where('id', $a->id)->increment($d['helpful'] ? 'helpful' : 'unhelpful');
        }

        return ['message' => $d['helpful'] ? 'Thank you — glad it helped.' : 'Thank you. We’ll make this clearer.'];
    }

    private function job(Job $j): array
    {
        return $j->only(['title', 'slug', 'location', 'department', 'type', 'pay', 'summary']) + ['path' => '/careers/'.$j->slug, 'closes_on' => $j->closes_on?->toDateString()];
    }

    public function careers()
    {
        return ['jobs' => Job::live()->orderBy('sort')->orderBy('id')->get()->map(fn ($j) => $this->job($j))];
    }

    public static function findJob(string $slug): ?Job
    {
        return Job::where('slug', $slug)->when(! self::preview(), fn ($q) => $q->live())->first();
    }

    public function vacancy(string $slug)
    {
        $j = self::findJob($slug);
        abort_unless($j, 404, 'This vacancy is closed.');
        $this->seen($j, 'j');

        return ['job' => $this->job($j) + ['body' => $j->body, 'draft' => $j->state() !== 'open']];
    }

    /** POST careers/{slug}/apply — the application and CV go to the console, with an email to us and to the applicant. */
    public function apply(Request $request, string $slug)
    {
        if ($request->filled('website')) { // honeypot
            return ['message' => 'Thank you.'];
        }
        $j = Job::live()->where('slug', $slug)->first();
        abort_unless($j, 404, 'This vacancy has closed.');
        $d = $request->validate(['name' => ['required', 'string', 'max:120'], 'email' => ['required', 'email:rfc', 'max:190'], 'phone' => ['nullable', 'string', 'max:40'], 'link' => ['nullable', 'url:http,https', 'max:250'],
            'message' => ['nullable', 'string', 'max:4000'], 'cv' => ['required', 'file', 'max:5120', 'mimes:pdf,doc,docx'], 'popia' => ['accepted']],
            ['cv.required' => 'Attach your CV.', 'cv.mimes' => 'Attach a PDF or Word document.', 'cv.max' => 'The CV may be 5 MB at most.', 'cv.uploaded' => 'The CV could not be uploaded. Try a smaller file.',
                'popia.accepted' => 'Please agree so that we may look at your application.', 'link.url' => 'Start the link with https://']);
        $f = $request->file('cv');
        $path = $f->store('site/applications');
        abort_unless($path, 500, 'The CV could not be saved. Please try again.');
        Application::create(['job_id' => $j->id, 'job_title' => $j->title, 'name' => $d['name'], 'email' => strtolower($d['email']), 'phone' => $d['phone'] ?? null, 'link' => $d['link'] ?? null, 'message' => $d['message'] ?? null,
            'cv_path' => $path, 'cv_name' => mb_substr(preg_replace('/[^\w .()-]+/u', '_', $f->getClientOriginalName()), 0, 150)]);
        try {
            Mail::to(config('platform.support.careers') ?: config('platform.support.email'))->send(new PlatformMessage('New application: '.$j->title, 'New application for '.$j->title,
                [$d['name'].' <'.$d['email'].'>', 'Read it and open the CV in the console under Careers → Applications.'], url('/console/index.html#/careers/applications'), 'Open applications'));
            Mail::to($d['email'])->send(new PlatformMessage('We received your application', 'Thank you, '.$d['name'], ['We received your application for '.$j->title.'. We will email you if we would like to take it further.']));
        } catch (Throwable $e) {
            report($e);
        }

        return ['message' => 'Thank you! We received your application and will be in touch by email.'];
    }

    public function status()
    {
        $parts = DB::connection('central')->table('site_components')->orderBy('sort')->orderBy('id')->get(['id', 'name', 'description', 'status']);
        $open = Incident::whereNull('resolved_at')->latest('starts_at')->get();
        $levels = array_keys(Incident::LEVELS);
        $worst = $parts->map(fn ($p) => (int) array_search($p->status, $levels, true))->max() ?? 0;
        $live = $open->filter(fn ($i) => $i->kind === 'incident');
        $past = Incident::whereNotNull('resolved_at')->where('resolved_at', '>=', now()->subDays(90))->latest('starts_at')->limit(50)->get();

        return ['overall' => $worst === 0 && $live->isNotEmpty() ? 'degraded' : $levels[$worst], 'levels' => Incident::LEVELS, 'components' => $parts,
            'open' => $open->filter(fn ($i) => $i->status !== 'scheduled')->map(fn ($i) => $i->out())->values(),
            'planned' => $open->filter(fn ($i) => $i->status === 'scheduled')->sortBy('starts_at')->map(fn ($i) => $i->out())->values(),
            'past' => $past->map(fn ($i) => $i->out())->values(), 'at' => now()->toIso8601String()];
    }

    /** GET /site-media/{id}/{name} */
    public function media(int $id)
    {
        $m = Media::findOrFail($id);

        return FileStore::serve($m->path, $m->mime, null, true, ['Cache-Control' => 'public, max-age=31536000, immutable', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** GET /blog/feed — for feed readers. */
    public function feed()
    {
        $host = 'https://'.config('platform.central_domain');
        $x = fn ($v) => htmlspecialchars((string) $v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $items = Article::with('category')->where('area', 'blog')->live()->latest('published_at')->limit(30)->get()->map(fn ($a) => '<item><title>'.$x($a->title).'</title><link>'.$x($host.$a->path()).'</link><guid>'.$x($host.$a->path()).'</guid>'
            .'<pubDate>'.$a->published_at->toRfc2822String().'</pubDate>'.($a->category ? '<category>'.$x($a->category->name).'</category>' : '').'<description>'.$x($a->description()).'</description></item>')->implode("\n");

        return response('<?xml version="1.0" encoding="UTF-8"?>'."\n".'<rss version="2.0"><channel><title>'.$x(config('platform.product_name').' blog').'</title><link>'.$x($host.'/blog').'</link><description>Product news and South African property market data.</description>'."\n".$items."\n</channel></rss>\n",
            200, ['Content-Type' => 'application/rss+xml; charset=utf-8']);
    }
}
