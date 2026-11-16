<?php

namespace Tests\Feature;

use Database\Seeders\RecordsFolderSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Files on Bunny Storage, against a fake Bunny API (an in-memory zone). */
class BunnyStorageTest extends TestCase
{
    use RefreshDatabase;

    private array $zone = [];

    private string $old;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        $this->withHeader('Referer', 'http://localhost:8000/auth/Login.html');
        $this->old = sys_get_temp_dir().'/bunny-test-'.uniqid();
        mkdir($this->old.'/documents', 0777, true);
        config(['filesystems.default' => 'bunny', 'filesystems.disks.bunny' => ['driver' => 'bunny', 'zone' => 'morena-files', 'key' => 'secret',
            'region' => 'jh', 'fallback_root' => $this->old, 'throw' => true], 'filesystems.disks.public.root' => $this->old.'-public']);
        Storage::forgetDisk('bunny');

        Http::fake(function (Request $r) {
            $prefix = 'https://jh.storage.bunnycdn.com/morena-files/';
            if (! str_starts_with($r->url(), $prefix) || $r->header('AccessKey')[0] !== 'secret') {
                return Http::response('Unauthorized', 401);
            }
            $path = rawurldecode(substr($r->url(), strlen($prefix)));

            return match ($r->method()) {
                'PUT' => (function () use ($path, $r) { $this->zone[$path] = $r->body(); return Http::response('{"HttpCode":201}', 201); })(),
                'DELETE' => (function () use ($path) { unset($this->zone[$path]); return Http::response('', 200); })(),
                default => (function () use ($path, $r) {
                    if (! isset($this->zone[$path])) {
                        return Http::response('', 404);
                    }
                    $body = $this->zone[$path];
                    $range = $r->header('Range')[0] ?? null;
                    if ($range && preg_match('/bytes=(\d+)-(\d*)/', $range, $m)) {
                        $end = $m[2] === '' ? strlen($body) - 1 : min((int) $m[2], strlen($body) - 1);
                        return Http::response(substr($body, (int) $m[1], $end - (int) $m[1] + 1), 206,
                            ['Content-Range' => "bytes {$m[1]}-$end/".strlen($body), 'Content-Length' => $end - (int) $m[1] + 1]);
                    }
                    return Http::response($body, 200, ['Content-Length' => strlen($body)]);
                })(),
            };
        });
    }

    protected function tearDown(): void
    {
        \Illuminate\Support\Facades\File::deleteDirectory($this->old);
        \Illuminate\Support\Facades\File::deleteDirectory($this->old.'-public');
        parent::tearDown();
    }

    public function test_uploads_go_to_bunny_and_download_through_the_app(): void
    {
        $this->actingAs($this->makeUser('admin'));
        $doc = $this->post('/api/v1/records/documents', ['folder_id' => RecordsFolderSeeder::byPath('Rentals/Lease Agreements')->id,
            'file' => UploadedFile::fake()->createWithContent('lease.pdf', '%PDF-1.4 lease on bunny')], ['Accept' => 'application/json'])->assertOk()->json();

        $stored = array_keys($this->zone);
        $this->assertCount(1, $stored);
        $this->assertStringEndsWith('.pdf', $stored[0]);
        $this->assertSame([], array_diff(scandir($this->old.'/documents'), ['.', '..']), 'nothing written to the server disk');

        $res = $this->get('/api/v1/documents/'.$doc['id'].'/download');
        $res->assertOk();
        $this->assertSame('%PDF-1.4 lease on bunny', $res->streamedContent());
        $this->assertStringContainsString('attachment', $res->headers->get('Content-Disposition'));

        // Video scrubbing: a Range request comes back as 206 with just those bytes.
        $part = $this->withHeader('Range', 'bytes=0-3')->get('/api/v1/documents/'.$doc['id'].'/download?inline=1');
        $part->assertStatus(206);
        $this->assertSame('%PDF', $part->streamedContent());
    }

    public function test_old_server_files_still_open_then_move_to_bunny(): void
    {
        file_put_contents($this->old.'/documents/old.pdf', '%PDF old file');
        $this->assertFalse(Storage::exists('documents/missing.pdf'));
        $this->assertSame('%PDF old file', Storage::get('documents/old.pdf')); // fallback before the move

        Artisan::call('morena:files-to-bunny', ['--seconds' => 30]);
        $this->assertStringContainsString('Nothing left to move', Artisan::output());
        $this->assertSame('%PDF old file', $this->zone['documents/old.pdf']);
        $this->assertFileDoesNotExist($this->old.'/documents/old.pdf');
        $this->assertSame('%PDF old file', Storage::get('documents/old.pdf'));

        // Old listing photos too, still shown at the same address.
        mkdir($this->old.'-public/listing-photos', 0777, true);
        file_put_contents($this->old.'-public/listing-photos/a.jpg', 'JPEGDATA');
        Artisan::call('morena:files-to-bunny');
        $this->assertSame('JPEGDATA', $this->zone['listing-photos/a.jpg']);
        $this->assertSame('JPEGDATA', $this->get('/media/listing-photos/a.jpg')->assertOk()->streamedContent());
    }

    public function test_wrong_password_is_reported_clearly(): void
    {
        config(['filesystems.disks.bunny.key' => 'wrong']);
        Storage::forgetDisk('bunny');
        $this->assertSame(1, Artisan::call('morena:files-to-bunny'));
        $this->assertStringContainsString('Cannot write to Bunny storage zone', Artisan::output());
    }
}
