<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TemplateGroupsTest extends TestCase
{
    use RefreshDatabase;

    public function test_templates_are_grouped_editable_and_deletable(): void
    {
        $this->seedReference();
        Storage::fake('local');
        $this->withHeader('Referer', 'http://localhost:8000/auth/Login.html');
        $this->actingAs($this->makeUser('admin'));
        $add = fn ($name, $group) => $this->post('/api/v1/document-templates', ['name' => $name, 'used_for' => 'x', 'group' => $group,
            'file' => UploadedFile::fake()->create($name.'.pdf', 20, 'application/pdf')], ['Accept' => 'application/json'])->assertOk()->json();
        $add('Lease agreement', 'rentals');
        $p = $add('POPIA policy', 'policies');
        $add('Offer to Purchase', 'sales');

        $this->assertSame(['POPIA policy'], array_column($this->getJson('/api/v1/document-templates?group=policies')->json('data'), 'name'));
        $this->assertSame(['Lease agreement'], array_column($this->getJson('/api/v1/document-templates?group=rentals')->json('data'), 'name'));

        $this->putJson('/api/v1/document-templates/'.$p['id'], ['group' => 'hr', 'name' => 'Leave policy'])->assertOk()->assertJson(['group' => 'hr', 'name' => 'Leave policy']);
        $this->deleteJson('/api/v1/document-templates/'.$p['id'])->assertNoContent();
        $this->assertCount(2, $this->getJson('/api/v1/document-templates')->json('data'));

        // Staff can read and download, not change.
        $this->actingAs($this->makeAgent()->user);
        $this->assertCount(2, $this->getJson('/api/v1/document-templates')->json('data'));
        $this->deleteJson('/api/v1/document-templates/'.$this->getJson('/api/v1/document-templates')->json('data.0.id'))->assertForbidden();
    }
}
