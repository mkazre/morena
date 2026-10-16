<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CertificatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_cpd_and_non_cpd_certificates_count_points(): void
    {
        $this->seedReference();
        Storage::fake('local');
        $this->withHeader('Referer', 'http://localhost:8000/auth/Login.html');
        $agent = $this->makeAgent();
        $agent->certification()->create(['status' => 'pending']);
        $this->actingAs($this->makeUser('hr'));
        $post = fn ($data) => $this->post('/api/v1/certificates', $data + ['staff_id' => $agent->id], ['Accept' => 'application/json'])->assertOk()->json();

        $c1 = $post(['title' => 'Property law update', 'type' => 'cpd', 'points' => 4, 'completed_on' => now()->toDateString(), 'file' => UploadedFile::fake()->create('cert.pdf', 10, 'application/pdf')]);
        $post(['title' => 'First aid', 'type' => 'non_cpd', 'points' => 5, 'completed_on' => now()->toDateString()]);
        $post(['title' => 'Last year CPD', 'type' => 'cpd', 'points' => 6, 'completed_on' => now()->subYear()->toDateString()]);

        $row = collect($this->getJson('/api/v1/certifications')->json('data'))->firstWhere('staff_id', $agent->id);
        $this->assertSame(4, $row['cpd_points']); // non-CPD and last year's don't count
        $this->assertCount(3, $row['certificates']);
        $this->assertEquals(0, collect($row['certificates'])->firstWhere('title', 'First aid')['points']);
        $this->get('/api/v1/certificates/'.$c1['id'].'/download')->assertOk();

        $this->post('/api/v1/certificates/'.$c1['id'], ['points' => 6], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame(6, collect($this->getJson('/api/v1/certifications')->json('data'))->firstWhere('staff_id', $agent->id)['cpd_points']);
        $this->deleteJson('/api/v1/certificates/'.$c1['id'])->assertForbidden(); // admin only
        $this->actingAs($this->makeUser('admin'));
        $this->deleteJson('/api/v1/certificates/'.$c1['id'])->assertNoContent();
        $this->assertSame(0, collect($this->getJson('/api/v1/certifications')->json('data'))->firstWhere('staff_id', $agent->id)['cpd_points']);

        $this->putJson('/api/v1/certifications/'.$agent->id, ['ffc_number' => 'FFC-2026-123', 'ffc_expiry' => now()->addYear()->toDateString()])->assertOk();
        $this->assertSame('FFC-2026-123', $agent->fresh()->ffc_number);
    }
}
