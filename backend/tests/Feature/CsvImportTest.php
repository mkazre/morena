<?php

namespace Tests\Feature;

use App\Models\Client;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class CsvImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_semicolon_excel_export_and_sample_template_import(): void
    {
        $this->seedReference();
        $this->withHeader('Referer', 'http://localhost:8000/auth/Login.html');
        $this->actingAs($this->makeUser('admin'));

        // South African Excel saves "CSV" with semicolons and a BOM; a quoted value contains a semicolon.
        $csv = "\xEF\xBB\xBFName;Email;Cell;Area\r\nLerato Khumalo;lerato@example.com;082 111 2233;\"Akasia; Rosslyn\"\r\n\r\n";
        $r = $this->post('/api/v1/clients/import', ['file' => UploadedFile::fake()->createWithContent('p24.csv', $csv), 'group' => 'buyer'], ['Accept' => 'application/json'])->assertOk()->json();
        $this->assertSame(1, $r['added']);
        $this->assertSame('Akasia; Rosslyn', Client::where('email', 'lerato@example.com')->value('area'));

        // The sample file imports as-is.
        $sample = $this->get('/api/v1/clients/import-template')->assertOk()->getContent();
        $r = $this->post('/api/v1/clients/import', ['file' => UploadedFile::fake()->createWithContent('sample.csv', $sample)], ['Accept' => 'application/json'])->assertOk()->json();
        $this->assertSame(3, $r['added']);
        $this->assertSame(['investor'], Client::where('email', 'sipho@example.com')->value('groups'));
        $this->assertSame('1985-01-01', Client::where('email', 'thandi@example.com')->first()->date_of_birth->toDateString());
    }
}
