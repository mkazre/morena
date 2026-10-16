<?php

namespace Tests\Feature;

use App\Models\DocumentFolder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RecordsDetailsTest extends TestCase
{
    use RefreshDatabase;

    public function test_upload_captures_property_landlord_and_tenant_and_finds_them(): void
    {
        $this->seedReference();
        Storage::fake('local');
        $this->withHeader('Referer', 'http://localhost:8000/auth/Login.html');
        $this->actingAs($this->makeUser('admin'));
        $folder = DocumentFolder::where('name', 'Lease Agreements')->first();

        $doc = $this->post('/api/v1/records/documents', ['folder_id' => $folder->id, 'file' => UploadedFile::fake()->create('lease.pdf', 20, 'application/pdf'),
            'tags' => ['property' => 'Unit 4, 12 Joan Road, Akasia', 'landlord' => 'Mr J Venter', 'landlord_phone' => '082 555 1111',
                'tenant' => 'Lerato K', 'tenant_phone' => '073 222 3333']], ['Accept' => 'application/json'])->assertOk()->json();
        $this->assertSame('082 555 1111', $doc['tags']['landlord_phone']);
        $this->assertSame('Lerato K', $doc['tags']['tenant']);

        foreach (['Joan Road', '073 222 3333', 'Venter'] as $term) {
            $this->assertCount(1, $this->getJson('/api/v1/records/documents?search='.urlencode($term))->json('data'), $term);
        }
    }
}
