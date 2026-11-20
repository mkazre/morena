<?php

namespace Tests\Feature;

use Tests\Concerns\WithTenancy;
use Tests\TestCase;

/** The marketing website on the central domain: clean addresses, robots and sitemap; agencies stay unindexed. */
class WebsiteTest extends TestCase
{
    use WithTenancy;

    public function test_site_pages_robots_and_sitemap(): void
    {
        $home = $this->get('http://crm.test/')->assertOk()->getContent();
        $this->assertStringContainsString('<base href="/site/">', $home);
        $this->assertStringContainsString('pricingTeaser', $home);
        $this->get('http://www.crm.test/pricing')->assertOk()->assertSee('Compare modules')->assertSee('site-platform.js');
        $this->get('http://crm.test/property-insights')->assertOk()->assertSee('<base href="/site/">', false);
        $this->get('http://crm.test/sign-up')->assertOk()->assertSee('Create my workspace');
        $this->get('http://crm.test/no-such-page')->assertNotFound()->assertSee('<base href="/site/">', false);
        $this->get('http://crm.test/api/v1/auth/me')->assertNotFound();

        $this->get('http://crm.test/robots.txt')->assertOk()->assertSee('Sitemap: https://crm.test/sitemap.xml')->assertDontSee("Disallow: /\n", false);
        $map = $this->get('http://crm.test/sitemap.xml')->assertOk()->getContent();
        $this->assertStringContainsString('<loc>https://crm.test/pricing</loc>', $map);
        $this->assertStringContainsString('<loc>https://crm.test/property-insights</loc>', $map);
        foreach (['sign-up', 'site-header', 'payment-success', '404'] as $hidden) {
            $this->assertStringNotContainsString('/'.$hidden.'<', $map);
        }

        $this->agency('acme', 'Acme Homes');
        $this->get('http://acme.crm.test/robots.txt')->assertOk()->assertSee("Disallow: /\n", false);
        $this->get('http://acme.crm.test/pricing')->assertNotFound(); // the site isn't inside agencies
        $this->get('http://acme.crm.test/')->assertRedirect('/auth/Login.html');
    }
}
