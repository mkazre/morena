<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\DocumentAccessLog;
use App\Models\DocumentCategory;
use App\Services\OfficePreview;
use Database\Seeders\RecordsFolderSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Agents read the records hub in the page; they don't upload to it or change it. */
class RecordsViewOnlyTest extends TestCase
{
    use RefreshDatabase;

    /** A zip built by hand (stored, deflated when $deflate), so the test needs no zip extension either. */
    private static function zip(array $files, bool $deflate = true): string
    {
        $out = '';
        $central = '';
        foreach ($files as $name => $data) {
            $body = $deflate ? gzdeflate($data) : $data;
            $method = $deflate ? 8 : 0;
            $crc = crc32($data);
            $offset = strlen($out);
            $out .= pack('VvvvvvVVVvv', 0x04034B50, 20, 0, $method, 0, 0, $crc, strlen($body), strlen($data), strlen($name), 0).$name.$body;
            $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014B50, 20, 20, 0, $method, 0, 0, $crc, strlen($body), strlen($data), strlen($name), 0, 0, 0, 0, 0, $offset).$name;
        }

        return $out.$central.pack('VvvvvVVv', 0x06054B50, 0, 0, count($files), count($files), strlen($central), strlen($out), 0);
    }

    private static function docx(): string
    {
        $w = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"';

        return self::zip(['word/document.xml' => '<?xml version="1.0"?><w:document '.$w.'><w:body>'
            .'<w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>Sole Mandate</w:t></w:r></w:p>'
            .'<w:p><w:r><w:rPr><w:b/></w:rPr><w:t>Seller:</w:t></w:r><w:r><w:t xml:space="preserve"> R Dube &lt;script&gt;alert(1)&lt;/script&gt;</w:t></w:r></w:p>'
            .'<w:tbl><w:tr><w:tc><w:p><w:r><w:t>Price</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>R 1 450 000</w:t></w:r></w:p></w:tc></w:tr></w:tbl>'
            .'</w:body></w:document>']);
    }

    private static function xlsx(): string
    {
        $m = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';

        return self::zip([
            'xl/workbook.xml' => '<?xml version="1.0"?><workbook '.$m.'><sheets><sheet name="Rent roll" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="worksheet" Target="worksheets/sheet1.xml"/></Relationships>',
            'xl/sharedStrings.xml' => '<?xml version="1.0"?><sst '.$m.'><si><t>Unit</t></si><si><t>Rent</t></si><si><t>Unit 4</t></si></sst>',
            'xl/worksheets/sheet1.xml' => '<?xml version="1.0"?><worksheet '.$m.'><sheetData><row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c></row>'
                .'<row r="2"><c r="A2" t="s"><v>2</v></c><c r="B2"><v>8500</v></c></row></sheetData></worksheet>',
        ], false);
    }

    private function doc(string $name, string $contents, ?string $path = 'Compliance/POPIA Policies'): Document
    {
        $file = 'records/'.$name;
        Storage::put($file, $contents);

        return Document::create(['name' => $name, 'category_id' => DocumentCategory::first()->id, 'file_path' => $file,
            'folder_id' => RecordsFolderSeeder::byPath($path)->id, 'version' => 1]);
    }

    public function test_agents_view_but_cannot_upload_or_change_records(): void
    {
        Storage::fake();
        $this->seedReference();
        $agent = $this->makeAgent();
        $this->actingAs($agent->user);
        $folder = RecordsFolderSeeder::byPath('Compliance/POPIA Policies');
        $doc = $this->doc('POPIA policy.pdf', "%PDF-1.4\n%fake");
        $this->assertSame(1, $doc->versions()->count()); // v1 is recorded when the document is created

        // Can't upload, edit, add a version or restore.
        $this->post('/api/v1/records/documents', ['folder_id' => $folder->id, 'file' => UploadedFile::fake()->create('mine.pdf', 10, 'application/pdf')],
            ['Accept' => 'application/json'])->assertForbidden();
        $this->putJson('/api/v1/records/documents/'.$doc->id, ['name' => 'Renamed'])->assertForbidden();
        $this->post('/api/v1/records/documents/'.$doc->id.'/versions', ['file' => UploadedFile::fake()->create('v2.pdf', 10)], ['Accept' => 'application/json'])->assertForbidden();
        $this->postJson('/api/v1/records/versions/'.$doc->versions()->first()->id.'/restore')->assertForbidden();
        $this->assertSame(1, Document::count());

        // Can read it in the page: inline, never as an attachment, and it is logged.
        $show = $this->getJson('/api/v1/records/documents/'.$doc->id)->assertOk();
        $this->assertSame('pdf', $show->json('view_kind'));
        $r = $this->get($show->json('view_url'))->assertOk();
        $this->assertStringStartsWith('inline', $r->headers->get('Content-Disposition'));
        $this->assertSame('application/pdf', $r->headers->get('Content-Type'));
        $this->assertSame('nosniff', $r->headers->get('X-Content-Type-Options'));
        $this->get($show->json('versions.0.view_url'))->assertOk();
        $this->assertSame(1, DocumentAccessLog::where('document_id', $doc->id)->where('action', 'viewed')->count()); // once an hour, not per request

        // A document from a deal can still be replaced by the agent from the deal page.
        $deal = $this->doc('Signed OTP.pdf', '%PDF-1.4', 'Sales/Mandates');
        $deal->update(['linked_model_type' => \App\Models\Deal::class, 'linked_model_id' => 1, 'uploaded_by' => $agent->user_id]);
        $this->post('/api/v1/records/documents/'.$deal->id.'/versions', ['file' => UploadedFile::fake()->create('otp-signed.pdf', 10)], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('version', 2);
    }

    public function test_managers_still_upload(): void
    {
        Storage::fake();
        $this->seedReference();
        $this->actingAs($this->makeUser('branch_manager', \App\Models\Branch::firstOrCreate(['name' => 'Sandton'])));
        // The records page lists the branch's agents for tagging (users and staff both have a branch_id).
        $this->getJson('/api/v1/staff?department=sales&status=active&per_page=200')->assertOk();
        $folder = RecordsFolderSeeder::byPath('Compliance/POPIA Policies');
        $this->post('/api/v1/records/documents', ['folder_id' => $folder->id, 'file' => UploadedFile::fake()->create('policy.pdf', 10, 'application/pdf')],
            ['Accept' => 'application/json'])->assertOk();
    }

    public function test_word_and_excel_files_show_as_a_safe_page(): void
    {
        Storage::fake();
        $this->seedReference();
        $this->actingAs($this->makeAgent()->user);

        $word = $this->doc('Mandate.docx', self::docx());
        $this->assertSame('page', $this->getJson('/api/v1/records/documents/'.$word->id)->json('view_kind'));
        $r = $this->get('/api/v1/records/documents/'.$word->id.'/view')->assertOk();
        $html = $r->getContent();
        $this->assertStringContainsString('<h1>Sole Mandate</h1>', $html);
        $this->assertStringContainsString('<b>Seller:</b>', $html);
        $this->assertStringContainsString('<td><p>R 1 450 000</p></td>', $html);
        $this->assertStringNotContainsString('<script>', $html); // the document's text is escaped
        $this->assertStringContainsString("default-src 'none'", $r->headers->get('Content-Security-Policy'));

        $sheet = $this->doc('Rent roll.xlsx', self::xlsx());
        $html = $this->get('/api/v1/records/documents/'.$sheet->id.'/view')->assertOk()->getContent();
        $this->assertStringContainsString('<h2>Rent roll</h2>', $html);
        $this->assertStringContainsString('<td>Unit 4</td><td class="n">8500</td>', $html);

        // Kinds a browser can't show are refused rather than downloaded.
        $old = $this->doc('Old.doc', 'binary');
        $this->assertSame('none', $this->getJson('/api/v1/records/documents/'.$old->id)->json('view_kind'));
        $this->get('/api/v1/records/documents/'.$old->id.'/view')->assertStatus(415);
    }

    public function test_a_damaged_office_file_is_explained_not_crashed(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'op');
        file_put_contents($tmp, 'not a zip at all');
        $this->assertStringContainsString('could not be read', OfficePreview::page($tmp, 'docx', 'Broken'));
        @unlink($tmp);
    }
}
