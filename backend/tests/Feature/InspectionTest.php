<?php

namespace Tests\Feature;

use App\Models\Inspection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class InspectionTest extends TestCase
{
    use RefreshDatabase;

    // 1×1 transparent PNG
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        $this->withHeader('Referer', 'http://localhost:8000/auth/Login.html');
        Storage::fake('local');
    }

    private function rateAll(array $rooms, string $condition = 'good'): array
    {
        return array_map(fn ($r) => ['key' => $r['key'], 'type' => $r['type'], 'name' => $r['name'],
            'items' => array_map(fn ($i) => ['key' => $i['key'], 'condition' => $condition], $r['items'])], $rooms);
    }

    private function sign(int $id, string $role, string $name)
    {
        return $this->postJson("/api/v1/inspections/$id/sign", ['role' => $role, 'name' => $name, 'image' => 'data:image/png;base64,'.self::PNG]);
    }

    public function test_full_incoming_then_outgoing_flow(): void
    {
        $agent = $this->makeAgent(name: 'Naledi Agent');
        $this->actingAs($agent->user);

        $tpl = $this->getJson('/api/v1/inspections/template')->assertOk()->json();
        $this->assertSame('Lounge', $tpl['room_types'][0]['label']);
        $this->assertContains('Garbage disposal', collect($tpl['room_types'])->firstWhere('type', 'kitchen')['items'] ? array_column(collect($tpl['room_types'])->firstWhere('type', 'kitchen')['items'], 'label') : []);

        $i = $this->postJson('/api/v1/inspections', ['type' => 'incoming'])->assertOk()->json();
        $this->assertSame('draft', $i['status']);
        $this->assertStringStartsWith('INS-', $i['reference']);
        $this->assertSame(['lounge', 'kitchen', 'dining', 'bedroom-1', 'bedroom-2', 'bathroom-1', 'outside'], array_column($i['rooms'], 'key'));
        $id = $i['id'];

        // Step 1 details; tampered rooms are rebuilt from the template (unknown types/items/values dropped).
        $rooms = $i['rooms'];
        $rooms[] = ['key' => 'bathroom-2', 'type' => 'bathroom', 'name' => 'En-suite', 'items' => []];
        $rooms[] = ['key' => 'evil', 'type' => 'spaceship', 'items' => []];
        $rooms[0]['items'][0] = ['key' => $rooms[0]['items'][0]['key'], 'condition' => 'exploded', 'notes' => 'Scuffed by door', 'rating' => 9];
        $res = $this->putJson("/api/v1/inspections/$id", ['tenant_name' => 'Thabo Mokoena', 'property_address' => '14 Rivonia Views, Sandton', 'rooms' => $rooms,
            'meters' => ['electricity' => '04512 kWh', 'bogus' => 'x'], 'keys_count' => 4, 'remotes_count' => 2])->assertOk()->json();
        $this->assertSame('En-suite', collect($res['rooms'])->firstWhere('key', 'bathroom-2')['name']);
        $this->assertNull(collect($res['rooms'])->firstWhere('key', 'evil'));
        $this->assertNull($res['rooms'][0]['items'][0]['condition']);
        $this->assertNull($res['rooms'][0]['items'][0]['rating']);
        $this->assertSame('Scuffed by door', $res['rooms'][0]['items'][0]['notes']);
        $this->assertSame(['electricity' => '04512 kWh'], $res['meters']);

        // Chunked upload (two chunks) of a photo attached to one item.
        $png = base64_decode(self::PNG);
        [$a, $b] = [substr($png, 0, 30), substr($png, 30)];
        $base = ['upload_id' => 'abcd1234-efgh', 'total' => 2, 'filename' => 'wall.png', 'mime' => 'image/png', 'room_key' => 'lounge', 'item_key' => 'walls-ceiling'];
        $this->post("/api/v1/inspections/$id/media", $base + ['index' => 0, 'chunk' => UploadedFile::fake()->createWithContent('c0', $a)], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('status', 'partial');
        $done = $this->postJson("/api/v1/inspections/$id/media", $base + ['index' => 1, 'data' => base64_encode($b)])->assertOk()->json();
        $this->assertSame('done', $done['status']);
        $this->assertSame('photo', $done['media']['kind']);
        $this->get($done['media']['url'])->assertOk();
        $this->get('/inspection-media/'.$done['media']['id'])->assertForbidden(); // unsigned link refused

        // Not-an-image disguised as PNG is rejected.
        $this->postJson("/api/v1/inspections/$id/media", ['upload_id' => 'zzzz9999', 'index' => 0, 'total' => 1, 'filename' => 'x.png', 'mime' => 'image/png', 'data' => base64_encode('<?php echo 1;')])
            ->assertUnprocessable();

        // Can't complete until everything is rated and signed.
        $this->postJson("/api/v1/inspections/$id/complete")->assertUnprocessable();
        $this->putJson("/api/v1/inspections/$id", ['rooms' => $this->rateAll($res['rooms'])])->assertOk()->assertJsonPath('progress.percent', 100);
        $this->sign($id, 'agent', 'Naledi Agent')->assertOk();
        $this->sign($id, 'tenant1', 'Thabo Mokoena')->assertOk()->assertJsonPath('missing', []);
        $this->postJson("/api/v1/inspections/$id/complete")->assertOk()->assertJsonPath('status', 'completed')->assertJsonPath('can_edit', false);
        $this->putJson("/api/v1/inspections/$id", ['comments' => 'late edit'])->assertStatus(423);

        // Outgoing starts from the incoming: same rooms, details copied, conditions blank.
        $out = $this->postJson('/api/v1/inspections', ['type' => 'outgoing', 'incoming_id' => $id])->assertOk()->json();
        $this->assertSame('Thabo Mokoena', $out['tenant_name']);
        $this->assertSame(array_column($res['rooms'], 'key'), array_column($out['rooms'], 'key'));
        $this->assertNull($out['rooms'][0]['items'][0]['condition']);
        $this->assertSame('good', $out['comparison']['items']['lounge|'.$out['rooms'][0]['items'][0]['key']]['condition']);

        $rooms = $this->rateAll($out['rooms']);
        $rooms[1]['items'][13] = ['key' => $out['rooms'][1]['items'][13]['key'], 'condition' => 'damaged', 'notes' => 'Stove plate broken', 'cost' => 850]; // kitchen stove
        $cmp = $this->putJson('/api/v1/inspections/'.$out['id'], ['rooms' => $rooms])->assertOk()->json('comparison');
        $this->assertCount(1, $cmp['worse']);
        $this->assertSame('Stove', $cmp['worse'][0]['item']);
        $this->assertEquals(850, $cmp['estimated_total']);
    }

    public function test_scoping_lock_and_reopen(): void
    {
        $a = $this->makeAgent();
        $b = $this->makeAgent();
        $this->actingAs($a->user);
        $id = $this->postJson('/api/v1/inspections', ['type' => 'incoming'])->json('id');

        $this->actingAs($b->user);
        $this->getJson("/api/v1/inspections/$id")->assertNotFound();
        $this->assertSame([], $this->getJson('/api/v1/inspections')->json('data'));

        $this->actingAs($this->makeUser('admin'));
        $this->assertCount(1, $this->getJson('/api/v1/inspections')->json('data'));
        Inspection::find($id)->update(['status' => 'completed']);
        $this->postJson("/api/v1/inspections/$id/reopen")->assertOk()->assertJsonPath('status', 'draft');

        $this->actingAs($a->user);
        Inspection::find($id)->update(['status' => 'completed']);
        $this->postJson("/api/v1/inspections/$id/reopen")->assertForbidden();
        $this->deleteJson("/api/v1/inspections/$id")->assertForbidden(); // only admins delete (into the Archive)
        $this->actingAs($this->makeUser('admin'));
        $this->deleteJson("/api/v1/inspections/$id")->assertNoContent();
        $this->assertNull(Inspection::find($id));
        $this->assertSame(1, \App\Models\ArchiveBatch::where('type', 'inspection')->count());

        $this->actingAs($this->makeUser('hr'));
        $this->getJson('/api/v1/inspections')->assertForbidden();
    }
}
