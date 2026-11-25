<?php

namespace App\Platform\Site;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Puts the website's first posts, help articles, vacancies and status parts in the database (once, by the migration). */
class StarterContent
{
    public static function install(): void
    {
        $db = DB::connection('central');
        if ($db->table('site_categories')->exists()) {
            return;
        }
        $at = ['created_at' => now(), 'updated_at' => now()];
        $category = fn (string $area, string $name, string $about, int $sort) => $db->table('site_categories')->insertGetId(['area' => $area, 'name' => $name, 'slug' => Str::slug($name), 'description' => $about, 'sort' => $sort] + $at);
        $article = fn (array $a) => $db->table('site_articles')->insert($a + ['slug' => Str::slug($a['title']), 'status' => 'published', 'author' => 'Morena CRM team'] + $at);

        $d = require database_path('content/website-blog.php');
        $ids = [];
        foreach ($d['categories'] as $i => [$name, $about]) {
            $ids[$name] = $category('blog', $name, $about, $i + 1);
        }
        foreach ($d['posts'] as [$cat, $title, $date, $excerpt, $body]) {
            $article(['area' => 'blog', 'category_id' => $ids[$cat], 'title' => $title, 'excerpt' => $excerpt, 'body' => Html::clean($body), 'published_at' => Carbon::parse($date.' 08:00')]);
        }
        $t = 0;
        foreach (require database_path('content/website-help.php') as $topic => [$about, $articles]) {
            $id = $category('help', $topic, $about, ++$t);
            foreach ($articles as $i => [$title, $excerpt, $body]) {
                $article(['area' => 'help', 'category_id' => $id, 'title' => $title, 'excerpt' => $excerpt, 'body' => Html::clean($body), 'sort' => $i + 1, 'published_at' => now()]);
            }
        }
        foreach ($d['jobs'] as $i => [$title, $place, $team, $summary, $body]) {
            $db->table('site_jobs')->insert(['title' => $title, 'slug' => Str::slug($title), 'location' => $place, 'department' => $team, 'type' => 'Full-time', 'summary' => $summary, 'body' => Html::clean($body), 'status' => 'open', 'sort' => $i + 1] + $at);
        }
        foreach ($d['components'] as $i => [$name, $about]) {
            $db->table('site_components')->insert(['name' => $name, 'description' => $about, 'sort' => $i + 1] + $at);
        }
    }
}
