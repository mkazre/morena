<?php

namespace App\Platform\Http\Controllers\Console;

use App\Platform\Site\Article;
use App\Platform\Site\Category;
use App\Platform\Site\Html;
use App\Platform\Site\Media;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** The website's blog and help centre (same editor, two areas) and the pictures used in them. */
class WebsiteController extends Base
{
    public const AREAS = ['blog' => 'Blog', 'help' => 'Help centre'];

    private function area(string $area): string
    {
        abort_unless(isset(self::AREAS[$area]), 404);

        return $area;
    }

    private function row(Article $a): array
    {
        return $a->only(['id', 'title', 'slug', 'excerpt', 'author', 'featured', 'sort', 'views', 'helpful', 'unhelpful', 'category_id']) + ['state' => $a->state(), 'category' => $a->category?->name,
            'published_at' => self::iso($a->published_at), 'updated_at' => self::iso($a->updated_at), 'path' => $a->path(), 'cover' => $a->cover?->url(), 'words' => str_word_count(Html::text($a->body))];
    }

    // ---- articles ------------------------------------------------------------------------------------

    public function index(string $area)
    {
        $this->area($area);
        $q = Article::with(['category', 'cover'])->where('area', $area);
        $q = $area === 'blog' ? $q->orderByRaw('case when status = ? then 0 else 1 end', ['draft'])->latest('published_at')->latest('id') : $q->orderBy('category_id')->orderBy('sort')->orderBy('id');

        return ['data' => $q->get()->map(fn ($a) => $this->row($a)), 'categories' => $this->categoryList($area)];
    }

    public function show(string $area, int $id)
    {
        $a = Article::with(['category', 'cover'])->where('area', $this->area($area))->findOrFail($id);
        $names = $this->names();

        return ['article' => $this->row($a) + $a->only(['body', 'seo_title', 'seo_description', 'cover_id']) + ['created_by' => $names[$a->created_by] ?? null, 'updated_by' => $names[$a->updated_by] ?? null],
            'categories' => $this->categoryList($area)];
    }

    public function save(Request $request, string $area, ?int $id = null)
    {
        $this->allow('website');
        $this->area($area);
        $a = $id ? Article::where('area', $area)->findOrFail($id) : new Article(['area' => $area, 'created_by' => $this->me()->id]);
        $d = $request->validate(['title' => ['required', 'string', 'max:160'], 'slug' => ['nullable', 'string', 'max:160'], 'excerpt' => ['nullable', 'string', 'max:300'], 'body' => ['nullable', 'string', 'max:400000'],
            'category_id' => [$area === 'help' ? 'required' : 'nullable', 'integer', Rule::exists('central.site_categories', 'id')->where('area', $area)], 'cover_id' => ['nullable', 'integer', Rule::exists('central.site_media', 'id')],
            'author' => ['nullable', 'string', 'max:120'], 'status' => ['required', Rule::in(['draft', 'published'])], 'published_at' => ['nullable', 'date'], 'featured' => ['nullable', 'boolean'],
            'seo_title' => ['nullable', 'string', 'max:160'], 'seo_description' => ['nullable', 'string', 'max:300']],
            ['title.required' => 'Give it a title.', 'category_id.required' => 'Choose a topic.']);
        $d['body'] = Html::clean($d['body'] ?? '');
        if ($d['status'] === 'published' && $d['body'] === '') {
            throw \Illuminate\Validation\ValidationException::withMessages(['body' => 'Write something before publishing.']);
        }
        $d['published_at'] = self::moment($d['published_at'] ?? null) ?? ($a->published_at ?: ($d['status'] === 'published' ? now() : null));
        if ($d['status'] === 'published' && ! $d['published_at']) {
            $d['published_at'] = now();
        }
        $slug = $this->slug($d['slug'] ?? null ?: $d['title'], Article::where('area', $area), $a);
        $old = collect($a->old_slugs ?? [])->push($a->slug)->filter()->reject(fn ($s) => $s === $slug)->unique()->values()->all();
        $was = $a->exists ? $a->state() : null;
        $a->fill(['slug' => $slug, 'old_slugs' => $old, 'featured' => (bool) ($d['featured'] ?? false), 'updated_by' => $this->me()->id, 'author' => ($d['author'] ?? null) ?: ($a->author ?: $this->me()->name)]
            + collect($d)->except(['slug', 'featured', 'author'])->all());
        if (! $a->exists) {
            $a->sort = (int) Article::where('area', $area)->where('category_id', $a->category_id)->max('sort') + 1;
        }
        $a->save();
        if ($a->featured) { // one at a time
            Article::where('area', $area)->where('id', '!=', $a->id)->update(['featured' => false]);
        }
        $what = $was === null ? 'written' : ($was !== $a->state() ? ['draft' => 'taken off the website', 'published' => 'published', 'scheduled' => 'scheduled'][$a->state()] : 'changed');
        $this->audit('website', self::AREAS[$area].': “'.$a->title.'” '.$what);

        return $this->show($area, $a->id);
    }

    /** POST …/{id}/action — publish, unpublish, duplicate, up, down */
    public function action(Request $request, string $area, int $id)
    {
        $this->allow('website');
        $a = Article::where('area', $this->area($area))->findOrFail($id);
        $do = $request->validate(['action' => ['required', Rule::in(['publish', 'unpublish', 'duplicate', 'up', 'down'])]])['action'];
        if ($do === 'publish') {
            abort_if((string) $a->body === '', 422, 'It has no text yet. Open it and write something first.');
            $a->update(['status' => 'published', 'published_at' => $a->published_at && $a->published_at->isPast() ? $a->published_at : now()]);
            $this->audit('website', self::AREAS[$area].': “'.$a->title.'” published');
        } elseif ($do === 'unpublish') {
            $a->update(['status' => 'draft']);
            $this->audit('website', self::AREAS[$area].': “'.$a->title.'” taken off the website');
        } elseif ($do === 'duplicate') {
            $n = $a->replicate(['views', 'helpful', 'unhelpful', 'old_slugs', 'featured', 'published_at']);
            $n->fill(['title' => mb_substr($a->title, 0, 150).' (copy)', 'status' => 'draft', 'created_by' => $this->me()->id, 'updated_by' => $this->me()->id]);
            $n->slug = $this->slug($n->title, Article::where('area', $area), $n);
            $n->save();

            return $this->index($area) + ['id' => $n->id];
        } else {
            self::move(Article::where('area', $area)->where('category_id', $a->category_id)->orderBy('sort')->orderBy('id')->get(), $a->id, $do);
        }

        return $this->index($area);
    }

    public function destroy(string $area, int $id)
    {
        $this->allow('website');
        $a = Article::where('area', $this->area($area))->findOrFail($id);
        $a->delete();
        $this->audit('website', self::AREAS[$area].': “'.$a->title.'” deleted');

        return $this->index($area);
    }

    // ---- categories / topics -------------------------------------------------------------------------

    private function categoryList(string $area)
    {
        return Category::where('area', $area)->withCount(['articles', 'articles as live_count' => fn ($q) => $q->live()])->orderBy('sort')->orderBy('name')->get()
            ->map(fn ($c) => $c->only(['id', 'name', 'slug', 'description', 'sort', 'articles_count', 'live_count']));
    }

    public function saveCategory(Request $request, string $area, ?int $id = null)
    {
        $this->allow('website');
        $c = $id ? Category::where('area', $this->area($area))->findOrFail($id) : new Category(['area' => $this->area($area), 'sort' => (int) Category::where('area', $area)->max('sort') + 1]);
        $d = $request->validate(['name' => ['required', 'string', 'max:80', Rule::unique('central.site_categories', 'name')->where('area', $area)->ignore($id)], 'description' => ['nullable', 'string', 'max:250']],
            ['name.unique' => 'That name is already used.']);
        $c->fill($d + ['slug' => $this->slug($d['name'], Category::where('area', $area), $c, 90)])->save();
        $this->audit('website', self::AREAS[$area].': '.($area === 'help' ? 'topic' : 'category').' “'.$c->name.'” '.($id ? 'changed' : 'added'));

        return $this->index($area);
    }

    public function categoryAction(Request $request, string $area, int $id)
    {
        $this->allow('website');
        $c = Category::where('area', $this->area($area))->findOrFail($id);
        $do = $request->validate(['action' => ['required', Rule::in(['up', 'down'])]])['action'];
        self::move(Category::where('area', $area)->orderBy('sort')->orderBy('name')->get(), $c->id, $do);

        return $this->index($area);
    }

    /** Its articles move to another one first (move_to), so none are left without a home. */
    public function deleteCategory(Request $request, string $area, int $id)
    {
        $this->allow('website');
        $c = Category::where('area', $this->area($area))->findOrFail($id);
        $d = $request->validate(['move_to' => ['nullable', 'integer', Rule::notIn([$id]), Rule::exists('central.site_categories', 'id')->where('area', $area)]]);
        if ($c->articles()->exists()) {
            abort_unless($d['move_to'] ?? null, 422, 'Choose where its articles go.');
            $c->articles()->update(['category_id' => $d['move_to']]);
        }
        $c->delete();
        $this->audit('website', self::AREAS[$area].': “'.$c->name.'” deleted');

        return $this->index($area);
    }

    // ---- shared --------------------------------------------------------------------------------------

    /** A free address made from the title (or typed). */
    public static function slug(string $from, $query, Model $for, int $max = 150): string
    {
        $base = trim(mb_substr(Str::slug($from), 0, $max), '-') ?: 'page';
        $base = in_array($base, ['feed', 'new'], true) ? $base.'-1' : $base;
        for ($n = 1, $s = $base; (clone $query)->where('slug', $s)->when($for->exists, fn ($q) => $q->where('id', '!=', $for->getKey()))->exists(); $s = $base.'-'.++$n);

        return $s;
    }

    /** Swap with the neighbour above or below. */
    public static function move($list, int $id, string $way): void
    {
        $ids = $list->pluck('id')->values()->all();
        $i = array_search($id, $ids, true);
        $j = $i + ($way === 'up' ? -1 : 1);
        if (isset($ids[$j])) {
            [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
        }
        foreach ($ids as $k => $x) {
            $list->firstWhere('id', $x)->update(['sort' => $k + 1]);
        }
    }

    // ---- pictures ------------------------------------------------------------------------------------

    public function media()
    {
        return ['data' => Media::latest('id')->limit(500)->get()->map(fn ($m) => $m->out())];
    }

    public function upload(Request $request)
    {
        $this->allow('website');
        $d = $request->validate(['file' => ['required', 'file', 'max:8192', 'mimes:jpg,jpeg,png,webp,gif', 'mimetypes:image/jpeg,image/png,image/webp,image/gif'], 'alt' => ['nullable', 'string', 'max:250']],
            ['file.mimes' => 'Choose a JPG, PNG, WebP or GIF picture.', 'file.max' => 'The picture may be 8 MB at most.', 'file.uploaded' => 'The picture could not be uploaded. Try a smaller one.']);
        $f = $d['file'];
        $size = @getimagesize($f->getRealPath());
        abort_unless($size, 422, 'That file is not a picture.');
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'][$f->getMimeType()] ?? 'jpg';
        $path = $f->storeAs('site/media', Str::lower((string) Str::ulid()).'.'.$ext);
        abort_unless($path, 500, 'The picture could not be saved.');
        $name = (Str::slug(mb_substr(pathinfo($f->getClientOriginalName(), PATHINFO_FILENAME), 0, 100)) ?: 'picture').'.'.$ext;
        $m = Media::create(['path' => $path, 'name' => $name, 'alt' => $d['alt'] ?? null, 'mime' => $f->getMimeType(), 'size' => $f->getSize(), 'width' => $size[0], 'height' => $size[1], 'created_by' => $this->me()->id]);

        return $m->out();
    }

    public function deleteMedia(int $id)
    {
        $this->allow('website');
        $m = Media::findOrFail($id);
        $used = $m->usedIn();
        abort_if((bool) $used, 422, 'Used in “'.($used[0] ?? '').'”'.(count($used) > 1 ? ' and '.(count($used) - 1).' more' : '').'. Take it out there first.');
        rescue(fn () => Storage::delete($m->path));
        $m->delete();

        return $this->media();
    }
}
