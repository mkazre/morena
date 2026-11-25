<?php

use App\Platform\Site\StarterContent;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What our people manage on the website from the console: blog, help centre, careers (with applications) and the status page. */
return new class extends Migration
{
    protected $connection = 'central';

    public function up(): void
    {
        $s = Schema::connection('central');
        $s->create('site_categories', function (Blueprint $t) {
            $t->id();
            $t->string('area', 10);                                  // blog, help
            $t->string('name', 80);
            $t->string('slug', 90);
            $t->string('description')->nullable();
            $t->unsignedSmallInteger('sort')->default(0);
            $t->timestamps();
            $t->unique(['area', 'slug']);
        });
        $s->create('site_media', function (Blueprint $t) {
            $t->id();
            $t->string('path');
            $t->string('name', 160);
            $t->string('alt')->nullable();
            $t->string('mime', 60);
            $t->unsignedInteger('size')->default(0);
            $t->unsignedInteger('width')->nullable();
            $t->unsignedInteger('height')->nullable();
            $t->foreignId('created_by')->nullable();
            $t->timestamps();
        });
        $s->create('site_articles', function (Blueprint $t) {
            $t->id();
            $t->string('area', 10);
            $t->foreignId('category_id')->nullable()->constrained('site_categories')->nullOnDelete();
            $t->string('title', 160);
            $t->string('slug', 160);
            $t->json('old_slugs')->nullable();                       // earlier addresses, sent on to the new one
            $t->string('excerpt', 300)->nullable();
            $t->longText('body')->nullable();
            $t->foreignId('cover_id')->nullable()->constrained('site_media')->nullOnDelete();
            $t->string('author', 120)->nullable();
            $t->string('status', 12)->default('draft');              // draft, published (in the future = scheduled)
            $t->timestamp('published_at')->nullable();
            $t->boolean('featured')->default(false);
            $t->unsignedSmallInteger('sort')->default(0);
            $t->string('seo_title', 160)->nullable();
            $t->string('seo_description', 300)->nullable();
            $t->unsignedInteger('views')->default(0);
            $t->unsignedInteger('helpful')->default(0);
            $t->unsignedInteger('unhelpful')->default(0);
            $t->foreignId('created_by')->nullable();
            $t->foreignId('updated_by')->nullable();
            $t->timestamps();
            $t->unique(['area', 'slug']);
            $t->index(['area', 'status', 'published_at']);
        });
        $s->create('site_jobs', function (Blueprint $t) {
            $t->id();
            $t->string('title', 160);
            $t->string('slug', 160)->unique();
            $t->string('location', 120)->nullable();
            $t->string('department', 80)->nullable();
            $t->string('type', 40)->nullable();                      // Full-time, Contract …
            $t->string('pay', 120)->nullable();
            $t->string('summary', 300)->nullable();
            $t->longText('body')->nullable();
            $t->string('status', 12)->default('draft');              // draft, open, closed
            $t->date('closes_on')->nullable();
            $t->unsignedSmallInteger('sort')->default(0);
            $t->unsignedInteger('views')->default(0);
            $t->foreignId('created_by')->nullable();
            $t->timestamps();
        });
        $s->create('site_applications', function (Blueprint $t) {
            $t->id();
            $t->foreignId('job_id')->nullable()->constrained('site_jobs')->nullOnDelete();
            $t->string('job_title', 160);
            $t->string('name', 120);
            $t->string('email', 190);
            $t->string('phone', 40)->nullable();
            $t->string('link')->nullable();
            $t->text('message')->nullable();
            $t->string('cv_path')->nullable();
            $t->string('cv_name', 160)->nullable();
            $t->string('stage', 12)->default('new');
            $t->timestamps();
        });
        $s->create('site_application_notes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('application_id')->constrained('site_applications')->cascadeOnDelete();
            $t->foreignId('platform_user_id')->nullable();
            $t->string('kind', 12)->default('note');
            $t->text('body');
            $t->timestamps();
        });
        $s->create('site_components', function (Blueprint $t) {
            $t->id();
            $t->string('name', 80);
            $t->string('description')->nullable();
            $t->string('status', 14)->default('operational');        // operational, degraded, partial, major, maintenance
            $t->unsignedSmallInteger('sort')->default(0);
            $t->timestamps();
        });
        $s->create('site_incidents', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 12)->default('incident');             // incident, maintenance
            $t->string('title', 160);
            $t->string('impact', 10)->default('minor');              // minor, major, critical
            $t->string('status', 14);
            $t->json('components')->nullable();
            $t->timestamp('starts_at')->nullable();
            $t->timestamp('ends_at')->nullable();                    // planned end of maintenance
            $t->timestamp('resolved_at')->nullable();
            $t->foreignId('created_by')->nullable();
            $t->timestamps();
        });
        $s->create('site_incident_updates', function (Blueprint $t) {
            $t->id();
            $t->foreignId('incident_id')->constrained('site_incidents')->cascadeOnDelete();
            $t->string('status', 14);
            $t->text('body');
            $t->foreignId('created_by')->nullable();
            $t->timestamps();
        });

        // The topics, posts and jobs the website already had, so nothing disappears when the pages start reading from here.
        StarterContent::install();
    }

    public function down(): void
    {
        foreach (['site_incident_updates', 'site_incidents', 'site_components', 'site_application_notes', 'site_applications', 'site_jobs', 'site_articles', 'site_media', 'site_categories'] as $t) {
            Schema::connection('central')->dropIfExists($t);
        }
    }
};
