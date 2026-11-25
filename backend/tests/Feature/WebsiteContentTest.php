<?php

namespace Tests\Feature;

use App\Platform\Mail\PlatformMessage;
use App\Platform\Models\PlatformUser;
use App\Platform\Site\Application;
use App\Platform\Site\Article;
use App\Platform\Site\Html;
use App\Platform\Site\Job;
use App\Platform\Site\Media;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\WithTenancy;
use Tests\TestCase;

/** Blog, help centre, careers and status page: managed in the console, shown on the website. */
class WebsiteContentTest extends TestCase
{
    use WithTenancy;

    private const A = 'http://crm.test/platform/api/site/';

    private const P = 'http://crm.test/api/public/site/';

    private ?PlatformUser $who = null;

    private function staff(?string $role = 'owner'): void
    {
        $this->who = $role ? PlatformUser::create(['name' => ucfirst($role), 'email' => $role.Str::random(4).'@platform.test', 'password' => 'Passw0rd-12345', 'role' => $role, 'two_factor_secret' => 'ABCDEFGHIJKLMNOP', 'two_factor_confirmed_at' => now()]) : null;
    }

    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        Auth::forgetGuards();
        if ($this->who) {
            $this->actingAs($this->who->fresh(), 'platform');
        }
        Auth::shouldUse('web');

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    public function test_the_websites_own_content_is_there_and_can_be_edited(): void
    {
        // Everything the pages had is in the database, live, and reachable.
        $this->assertCount(6, $this->getJson(self::P.'blog')->assertOk()->json('posts'));
        $topics = $this->getJson(self::P.'help')->assertOk()->json('topics');
        $this->assertSame(['Getting started', 'Sales & Pipeline', 'Property Insights', 'Rentals & Trust', 'Accounting & Payroll', 'Billing & plans'], array_column($topics, 'name'));
        $this->assertCount(4, $topics[0]['articles']);
        $this->assertCount(4, $this->getJson(self::P.'careers')->assertOk()->json('jobs'));
        $this->getJson(self::P.'status')->assertOk()->assertJsonPath('overall', 'operational')->assertJsonCount(7, 'components');
        foreach (Article::all() as $a) {
            $this->assertNotSame('', $a->body);
            $this->assertSame(Html::clean($a->body), $a->body, $a->title);
        }
        $this->get('http://crm.test/blog/what-popia-actually-requires-from-your-agency')->assertOk()->assertSee('<title>What POPIA actually requires from your agency', false)->assertSee('application/ld+json', false);
        $this->get('http://crm.test/help-centre/inviting-your-team')->assertOk()->assertSee('<base href="/site/">', false);
        $this->get('http://crm.test/careers/product-designer')->assertOk()->assertSee('JobPosting', false);
        $this->get('http://crm.test/blog/no-such-post')->assertNotFound();
        $this->get('http://crm.test/status')->assertOk();
        $this->get('http://crm.test/sitemap.xml')->assertOk()->assertSee('/blog/branded-mobile-apps-explained')->assertSee('/careers/product-designer')->assertDontSee('/blog-article');
        $this->get('http://crm.test/blog/feed')->assertOk()->assertSee('<rss', false)->assertSee('Branded mobile apps, explained');

        // Edit and rename one: the old address is sent on.
        $this->staff();
        $id = Article::where('slug', 'branded-mobile-apps-explained')->value('id');
        $row = $this->getJson(self::A.'blog/'.$id)->assertOk()->json('article');
        $this->putJson(self::A.'blog/'.$id, ['title' => 'Your own app', 'slug' => 'your-own-app', 'body' => $row['body'].'<p>More.</p>', 'category_id' => $row['category_id'], 'status' => 'published', 'published_at' => $row['published_at'], 'featured' => true])
            ->assertOk()->assertJsonPath('article.slug', 'your-own-app')->assertJsonPath('article.state', 'published');
        $this->staff(null);
        $this->get('http://crm.test/blog/branded-mobile-apps-explained')->assertRedirect('http://crm.test/blog/your-own-app');
        $this->getJson(self::P.'blog/your-own-app')->assertOk()->assertJsonPath('post.title', 'Your own app')->assertJsonPath('post.featured', true)->assertJsonCount(3, 'more');
        $this->getJson(self::P.'blog/your-own-app');
        $this->assertSame(1, Article::find($id)->views); // one visitor, one day

        // Delete one.
        $this->staff();
        $this->deleteJson(self::A.'blog/'.$id)->assertOk()->assertJsonCount(5, 'data');
        $this->getJson(self::P.'blog/your-own-app')->assertNotFound();
    }

    public function test_writing_publishing_scheduling_and_previewing(): void
    {
        $this->staff('website');
        $this->postJson(self::A.'blog', ['title' => 'Hi', 'status' => 'published'])->assertUnprocessable()->assertJsonValidationErrors('body');
        $this->postJson(self::A.'help', ['title' => 'Hi', 'status' => 'draft'])->assertUnprocessable()->assertJsonValidationErrors('category_id');
        $o = $this->postJson(self::A.'blog', ['title' => 'A new post', 'status' => 'draft', 'body' => '<p onclick="x()">Hello <script>alert(1)</script><b>world</b> <a href="javascript:alert(1)">bad</a></p>'])->assertOk();
        $o->assertJsonPath('article.state', 'draft')->assertJsonPath('article.body', '<p>Hello <strong>world</strong> bad</p>')->assertJsonPath('article.slug', 'a-new-post')->assertJsonPath('article.author', 'Website');
        $id = $o->json('article.id');
        $this->assertSame('a-new-post-2', $this->postJson(self::A.'blog', ['title' => 'A new post', 'status' => 'draft'])->json('article.slug'));

        // A draft is seen only by our people, and only as a preview.
        $this->getJson(self::P.'blog/a-new-post')->assertNotFound();
        $this->getJson(self::P.'blog/a-new-post?preview=1')->assertOk()->assertJsonPath('post.draft', true);
        $this->get('http://crm.test/blog/a-new-post?preview=1')->assertOk()->assertSee('noindex');
        $this->staff(null);
        $this->getJson(self::P.'blog/a-new-post?preview=1')->assertNotFound();

        $this->staff('website');
        $this->putJson(self::A.'blog/'.$id, ['title' => 'A new post', 'status' => 'published', 'body' => '<p>Text</p>', 'published_at' => now()->addDay()->toIso8601String()])->assertOk()->assertJsonPath('article.state', 'scheduled');
        $this->getJson(self::P.'blog/a-new-post')->assertNotFound();
        $this->travel(2)->days();
        $this->getJson(self::P.'blog/a-new-post')->assertOk();
        $this->postJson(self::A.'blog/'.$id.'/action', ['action' => 'unpublish'])->assertOk();
        $this->getJson(self::P.'blog/a-new-post')->assertNotFound();
        $copy = $this->postJson(self::A.'blog/'.$id.'/action', ['action' => 'duplicate'])->assertOk()->json('id');
        $this->assertSame(['A new post (copy)', 'draft'], [Article::find($copy)->title, Article::find($copy)->status]);

        // Topics: order, and deleting moves the articles.
        $d = $this->getJson(self::A.'help')->json();
        [$first, $second] = $d['categories'];
        $this->postJson(self::A.'help/categories/'.$second['id'].'/action', ['action' => 'up'])->assertOk()->assertJsonPath('categories.0.id', $second['id']);
        $this->deleteJson(self::A.'help/categories/'.$first['id'])->assertUnprocessable();
        $this->deleteJson(self::A.'help/categories/'.$first['id'], ['move_to' => $second['id']])->assertOk()->assertJsonCount(5, 'categories');
        $this->assertSame(8, Article::where('category_id', $second['id'])->count());
        $this->postJson(self::A.'help/categories', ['name' => $second['name']])->assertUnprocessable();
        $this->postJson(self::A.'help/categories', ['name' => 'Mobile app'])->assertOk();
        $a = Article::where('category_id', $second['id'])->orderBy('sort')->orderBy('id')->get();
        $this->postJson(self::A.'help/'.$a[0]->id.'/action', ['action' => 'down'])->assertOk();
        $this->assertSame($a[1]->id, Article::where('category_id', $second['id'])->orderBy('sort')->value('id'));
        $this->postJson(self::P.'help/'.$a[0]->slug.'/helpful', ['helpful' => true])->assertOk();
        $this->postJson(self::P.'help/'.$a[0]->slug.'/helpful', ['helpful' => true])->assertOk();
        $this->assertSame(1, $a[0]->fresh()->helpful);

        // Roles: finance and sales only look; support writes but never sees applications.
        $this->staff('sales');
        $this->getJson(self::A.'blog')->assertOk();
        $this->postJson(self::A.'blog', ['title' => 'X', 'status' => 'draft'])->assertForbidden();
        $this->deleteJson(self::A.'blog/'.$id)->assertForbidden();
        $this->postJson(self::A.'status/components', ['name' => 'X'])->assertForbidden();
        $this->staff('support');
        $this->getJson(self::A.'applications')->assertForbidden();
        $this->postJson(self::A.'blog', ['title' => 'From support', 'status' => 'draft'])->assertOk();
        $this->staff(null);
        $this->getJson(self::A.'blog')->assertUnauthorized();
        $this->assertTrue(DB::connection('central')->table('platform_audit')->where('label', 'like', '%A new post%scheduled%')->exists());
    }

    public function test_text_is_made_safe(): void
    {
        $this->assertSame('<p>A</p><h2>B</h2><ul><li>C</li></ul>', Html::clean('<div style="color:red">A</div><h1 class="x">B</h1><ul><li>C</li></ul>'));
        $this->assertSame('<p>Café &amp; “ok”</p>', Html::clean('Café &amp; “ok”'));
        $this->assertSame('', Html::clean('<p>&nbsp;<br></p><script>x</script>'));
        $this->assertSame('<p><img src="/site-media/3/a.webp" alt="A &quot;b&quot;" loading="lazy"></p>', Html::clean('<p><img src="/site-media/3/a.webp" onerror="x" alt=\'A "b"\'></p><img src="data:text/html,x"><img src="http://x.test/a.png">'));
        $this->assertStringContainsString('youtube-nocookie.com/embed/abc123', Html::clean('<iframe src="https://www.youtube-nocookie.com/embed/abc123" onload="x()"></iframe>'));
        $this->assertSame('', Html::clean('<iframe src="https://evil.test/"></iframe><svg><a href="x">y</a></svg>'));
        foreach (['javascript:alert(1)', 'JaVaScRiPt:alert(1)', 'data:text/html,x', '//evil.test', '/\\evil.test', "java\tscript:alert(1)", 'vbscript:x'] as $bad) {
            $this->assertStringNotContainsString('href', Html::clean('<a href="'.$bad.'">x</a>'), $bad);
        }
        $this->assertSame('<p><a href="https://x.test/a" target="_blank" rel="noopener noreferrer">x</a> <a href="/pricing">p</a></p>', Html::clean('<a href="https://x.test/a">x</a> <a href="/pricing">p</a>'));
        $this->assertStringNotContainsString('<img', Html::clean('&lt;img src=x onerror=alert(1)&gt;'));
        $this->assertSame('One two three', Html::text('<h2>One</h2><p>two</p><ul><li>three</li></ul>'));
    }

    public function test_pictures(): void
    {
        $this->staff('website');
        $m = $this->postJson(self::A.'media', ['file' => UploadedFile::fake()->image('My House.png', 800, 600), 'alt' => 'A house'])->assertOk()->json();
        $this->assertSame([800, 600, 'my-house.png'], [$m['width'], $m['height'], $m['name']]);
        $this->postJson(self::A.'media', ['file' => UploadedFile::fake()->create('x.svg', 2, 'image/svg+xml')])->assertUnprocessable();
        $this->postJson(self::A.'media', ['file' => UploadedFile::fake()->createWithContent('x.png', '<?php echo 1;')])->assertUnprocessable();
        $id = $this->postJson(self::A.'blog', ['title' => 'With a picture', 'status' => 'published', 'body' => '<p>Text</p>', 'cover_id' => $m['id']])->assertOk()->assertJsonPath('article.cover', $m['url'])->json('article.id');
        $this->deleteJson(self::A.'media/'.$m['id'])->assertUnprocessable()->assertJsonPath('message', 'Used in “With a picture”. Take it out there first.');
        $this->staff(null);
        $r = $this->get('http://crm.test'.$m['url'])->assertOk();
        $this->assertStringContainsString('image/png', $r->headers->get('Content-Type'));
        $this->assertSame('nosniff', $r->headers->get('X-Content-Type-Options'));
        $this->staff('website');
        $this->deleteJson(self::A.'blog/'.$id)->assertOk();
        $path = Media::find($m['id'])->path;
        $this->deleteJson(self::A.'media/'.$m['id'])->assertOk()->assertJsonCount(0, 'data');
        $this->assertFalse(Storage::exists($path));
    }

    public function test_jobs_and_applications(): void
    {
        Mail::fake();
        $this->staff('website');
        $this->postJson(self::A.'careers', ['title' => 'Tester', 'status' => 'open'])->assertUnprocessable()->assertJsonValidationErrors('body');
        $this->postJson(self::A.'careers', ['title' => 'Tester', 'status' => 'open', 'body' => '<p>x</p>', 'closes_on' => now()->subDay()->toDateString()])->assertUnprocessable()->assertJsonValidationErrors('closes_on');
        $id = $this->postJson(self::A.'careers', ['title' => 'Tester', 'status' => 'open', 'body' => '<p>Test things</p>', 'type' => 'Contract', 'location' => 'Durban', 'closes_on' => now()->addDays(3)->toDateString()])->assertOk()->json('job.id');
        $this->staff(null);
        $this->getJson(self::P.'careers/tester')->assertOk()->assertJsonPath('job.location', 'Durban');

        $apply = fn (array $d = []) => $this->postJson(self::P.'careers/tester/apply', $d + ['name' => 'Ann', 'email' => 'Ann@x.test', 'message' => 'Hi', 'cv' => UploadedFile::fake()->create('cv.pdf', 40, 'application/pdf'), 'popia' => '1']);
        $apply(['popia' => null])->assertUnprocessable()->assertJsonValidationErrors('popia');
        $apply(['cv' => UploadedFile::fake()->create('cv.exe', 10)])->assertUnprocessable()->assertJsonValidationErrors('cv');
        $apply(['website' => 'spam'])->assertOk();
        $this->assertSame(0, Application::count());
        $apply()->assertOk();
        $a = Application::first();
        $this->assertSame(['ann@x.test', 'Tester', 'new'], [$a->email, $a->job_title, $a->stage]);
        Storage::assertExists($a->cv_path);
        Mail::assertSent(PlatformMessage::class, 2);

        $this->staff('website');
        $this->getJson('http://crm.test/platform/api/dashboard')->assertOk()->assertJsonPath('new_applications', 1);
        $this->getJson(self::A.'applications')->assertOk()->assertJsonPath('data.0.name', 'Ann');
        $this->get(self::A.'applications/'.$a->id.'/cv')->assertOk()->assertDownload('cv.pdf');
        $this->putJson(self::A.'applications/'.$a->id, ['stage' => 'interview'])->assertOk()->assertJsonPath('application.stage', 'interview');
        $this->putJson(self::A.'applications/'.$a->id, ['note' => 'Good call'])->assertOk()->assertJsonPath('notes.0.body', 'Good call');
        $this->putJson(self::A.'applications/'.$a->id, ['subject' => 'Interview', 'email' => "Hello\n\nMonday?"])->assertOk()->assertJsonPath('notes.0.kind', 'email');
        Mail::assertSent(PlatformMessage::class, 3);
        $this->postJson(self::A.'careers/'.$id.'/action', ['action' => 'close'])->assertOk();
        $this->getJson(self::P.'careers/tester')->assertNotFound();
        $apply()->assertNotFound();
        $this->postJson(self::A.'careers/'.$id.'/action', ['action' => 'open'])->assertOk();
        $this->travel(5)->days(); // past its closing date
        $this->getJson(self::P.'careers/tester')->assertNotFound();
        $this->deleteJson(self::A.'careers/'.$id)->assertOk();
        $this->assertNull($a->fresh()->job_id); // the application stays

        // POPIA: gone after 12 months, with the CV.
        $this->travel(11)->months();
        $this->artisan('site:tidy')->assertSuccessful();
        $this->assertSame(1, Application::count());
        $this->travel(2)->months();
        $this->artisan('site:tidy')->assertSuccessful();
        $this->assertSame(0, Application::count());
        Storage::assertMissing($a->cv_path);
    }

    public function test_status_page(): void
    {
        $this->freezeSecond();
        $this->staff('website');
        $parts = $this->getJson(self::A.'status')->json('components');
        [$a, $b] = [$parts[0]['id'], $parts[3]['id']];
        $this->postJson(self::A.'status/incidents', ['kind' => 'incident', 'status' => 'scheduled', 'title' => 'X', 'body' => 'Y'])->assertUnprocessable();
        $d = $this->postJson(self::A.'status/incidents', ['kind' => 'incident', 'status' => 'investigating', 'title' => 'Slow sign-in', 'impact' => 'major', 'components' => [$a, $b], 'level' => 'partial', 'body' => 'Looking.'])->assertOk()->json();
        $id = $d['incidents'][0]['id'];
        $p = fn () => $this->getJson(self::P.'status')->assertOk();
        $p()->assertJsonPath('overall', 'partial')->assertJsonPath('open.0.title', 'Slow sign-in')->assertJsonMissingPath('open.0.updates.0.by');
        $second = $this->postJson(self::A.'status/incidents', ['kind' => 'incident', 'status' => 'investigating', 'title' => 'Email late', 'components' => [$b], 'level' => 'degraded', 'body' => 'Looking.'])->json('incidents');
        $this->postJson(self::A.'status/incidents/'.$id.'/updates', ['status' => 'resolved', 'body' => 'Fixed.'])->assertOk();
        // The part the other incident still affects stays as it is.
        $this->assertSame(['operational', 'degraded'], DB::connection('central')->table('site_components')->whereIn('id', [$a, $b])->orderBy('id')->pluck('status')->all());
        $p()->assertJsonPath('overall', 'degraded')->assertJsonPath('past.0.title', 'Slow sign-in')->assertJsonCount(2, 'past.0.updates');
        $other = collect($second)->firstWhere('title', 'Email late')['id'];
        $this->deleteJson(self::A.'status/incidents/'.$other)->assertOk();
        $p()->assertJsonPath('overall', 'operational');

        $m = $this->postJson(self::A.'status/incidents', ['kind' => 'maintenance', 'status' => 'scheduled', 'title' => 'Upgrade', 'starts_at' => now()->addDay()->utc()->toIso8601ZuluString(), 'ends_at' => now()->addDay()->addHour()->utc()->toIso8601ZuluString(), 'components' => [$a], 'body' => 'Read-only for an hour.'])->assertOk()->json('incidents');
        $mid = collect($m)->firstWhere('title', 'Upgrade')['id'];
        $p()->assertJsonPath('overall', 'operational')->assertJsonPath('planned.0.title', 'Upgrade');
        // Browsers send UTC; it comes back as the same moment.
        $this->assertTrue(now()->addDay()->startOfSecond()->equalTo(\Illuminate\Support\Carbon::parse($p()->json('planned.0.starts_at'))));
        $this->postJson(self::A.'status/incidents/'.$mid.'/updates', ['status' => 'in_progress', 'body' => 'Started.'])->assertOk();
        $p()->assertJsonPath('overall', 'maintenance');
        $this->putJson(self::A.'status/incidents/'.$mid, ['title' => 'Upgrade 2', 'starts_at' => now()->toIso8601String(), 'components' => [$a]])->assertOk();
        $this->postJson(self::A.'status/incidents/'.$mid.'/updates', ['status' => 'completed', 'body' => 'Done.'])->assertOk();
        $p()->assertJsonPath('overall', 'operational');
        $this->putJson(self::A.'status/components/'.$a, ['status' => 'major'])->assertOk();
        $p()->assertJsonPath('overall', 'major');
        $this->postJson(self::A.'status/components', ['name' => 'Telephones'])->assertOk()->assertJsonCount(8, 'components');
        $this->deleteJson(self::A.'status/components/'.$a)->assertOk()->assertJsonCount(7, 'components');
    }
}
