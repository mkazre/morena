<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\BrandingController;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Each agency's colour, logo and app icon reach every page, email and public page. */
class WhiteLabelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        Storage::fake();
    }

    public function test_default_brand_is_morena_and_admins_can_change_the_colour(): void
    {
        $this->get('/branding/theme.css')->assertOk()->assertHeader('Content-Type', 'text/css; charset=utf-8')->assertSee('default colours');
        $this->getJson('/api/v1/branding')->assertJsonPath('brand.primary', '#7a1528')->assertJsonPath('brand.custom', false);
        $this->get('/branding/logo')->assertOk()->assertHeader('Content-Type', 'image/png');

        $this->actingAs($this->makeAgent()->user);
        $this->putJson('/api/v1/settings/branding', ['brand_color' => '#1d4ed8'])->assertForbidden();

        $this->actingAs($this->makeUser('admin'));
        $this->putJson('/api/v1/settings/branding', ['brand_color' => 'blue'])->assertUnprocessable();
        $br = $this->putJson('/api/v1/settings/branding', ['brand_color' => '#1D4ED8'])->assertOk()->json();
        $this->assertSame('#1d4ed8', $br['brand']['primary']);
        $this->assertTrue($br['brand']['custom']);
        $this->assertGreaterThan(4.5, $br['brand']['white_text_contrast']);
        $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', $br['brand']['dark']);
        $this->assertNotSame($br['brand']['primary'], $br['brand']['dark']);
        // The sign-in panel follows the brand until someone designs their own.
        $this->assertSame($br['brand']['dark'], $br['login']['gradient']['stops'][1]['color']);

        $css = $this->get('/branding/theme.css')->assertOk()->getContent();
        $this->assertStringContainsString('html:root{--maroon:#1d4ed8;--maroon-dark:'.$br['brand']['dark'], $css);
        $this->getJson('/branding/manifest.webmanifest')->assertOk()->assertJsonPath('theme_color', '#1d4ed8');

        // Emails, opt-out page, public valuation widget and cards use it too.
        $html = view('emails.branded', ['body' => 'Hello https://example.com'])->render();
        $this->assertStringContainsString('background:#1d4ed8', $html);
        $this->assertStringNotContainsString('#7a1528', $html);

        $this->putJson('/api/v1/settings/branding', ['brand_color' => null])->assertOk()->assertJsonPath('brand.primary', '#7a1528');
    }

    public function test_logo_and_icon_uploads(): void
    {
        $this->actingAs($this->makeUser('admin'));
        $this->postJson('/api/v1/settings/brand-files/logo', ['file' => UploadedFile::fake()->image('logo.png', 400, 120)])->assertOk()->assertJsonPath('has_logo', true);
        $path = Setting::current()->logo_path;
        Storage::assertExists($path);
        $this->get('/branding/logo')->assertOk();

        $this->postJson('/api/v1/settings/brand-files/icon', ['file' => UploadedFile::fake()->image('icon.png', 400, 200)])->assertUnprocessable();
        $this->postJson('/api/v1/settings/brand-files/icon', ['file' => UploadedFile::fake()->image('icon.png', 512, 512)])->assertOk()->assertJsonPath('has_icon', true);
        $this->getJson('/branding/manifest.webmanifest')->assertJsonPath('icons.0.src', '/branding/icon?s=192');

        $evil = UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $this->postJson('/api/v1/settings/brand-files/logo', ['file' => $evil])->assertUnprocessable();
        $this->postJson('/api/v1/settings/brand-files/other', ['file' => UploadedFile::fake()->image('x.png')])->assertNotFound();

        $this->deleteJson('/api/v1/settings/brand-files/logo')->assertOk()->assertJsonPath('has_logo', false);
        Storage::assertMissing($path);
    }

    public function test_platform_agencies_without_a_logo_get_their_name_and_initial(): void
    {
        Setting::current()->update(['company_name' => 'Acme & Sons Homes', 'brand_color' => '#0f766e']);
        config(['platform.enabled' => true]); // (requests would need an agency subdomain: call the routes' actions directly)

        $logo = BrandingController::logo();
        $this->assertSame('image/svg+xml', $logo->headers->get('Content-Type'));
        $this->assertStringContainsString('Acme &amp; Sons Homes', $logo->getContent());
        $icon = BrandingController::icon()->getContent();
        $this->assertStringContainsString('fill="#0f766e"', $icon);
        $this->assertStringContainsString('>A</text>', $icon);
        $this->assertSame('Acme & Sons ', BrandingController::manifest()->getData(true)['short_name']);
        config(['platform.enabled' => false]);

        // Two-factor apps list the agency, not Morena.
        $this->actingAs($this->makeUser('admin'));
        $this->postJson('/api/v1/auth/two-factor/setup')->assertOk()->assertJson(fn ($j) => $j->where('uri', fn ($u) => str_contains($u, 'issuer=Acme%20%26%20Sons%20Homes'))->etc());
    }
}
