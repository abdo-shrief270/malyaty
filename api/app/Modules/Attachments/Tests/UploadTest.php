<?php

require_once __DIR__.'/Helpers.php';

use App\Modules\Attachments\Actions\AddAttachment;
use App\Modules\Attachments\Models\Attachment;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(fn () => setUpAttachments());

it('attaches a file to a record', function () {
    $workspace = workspaceWithRecords();
    $record = recordOf($workspace);

    $response = upload($workspace->owner, $workspace, $record, ['kind' => 'warranty', 'expires_on' => '2028-05-31'])
        ->assertCreated()->assertContract()
        ->assertJsonPath('data.attachable_type', 'fx_record')
        ->assertJsonPath('data.attachable_id', $record->id)
        ->assertJsonPath('data.kind', 'warranty')
        ->assertJsonPath('data.original_name', 'receipt.pdf')
        ->assertJsonPath('data.mime', 'application/pdf')
        ->assertJsonPath('data.size', 100)
        ->assertJsonPath('data.expires_on', '2028-05-31')
        ->assertJsonPath('data.uploaded_by', $workspace->owner_id);

    $attachment = Tenants::within($workspace, fn () => Attachment::query()->sole());
    expect($response->json('data.id'))->toBe($attachment->id)
        // The alias, not the class.
        ->and($attachment->getRawOriginal('attachable_type'))->toBe('fx_record')
        ->and($attachment->path)->toMatch("~^attachments/{$workspace->id}/[A-Za-z0-9]{40}\\.pdf$~")
        ->and((string) $response->getContent())->not->toContain($attachment->path)
        ->and(storedBytes($workspace))->toBe(100);
    Storage::disk('local')->assertExists($attachment->path);

    $log = Tenants::within($workspace, fn () => ActivityLog::query()->where('action', 'attachment.added')->sole());
    expect($log->subject_id)->toBe($attachment->id)->and($log->private_to)->toBeNull()
        ->and($log->changes)->toMatchArray(['attachable_type' => 'fx_record', 'attachable_id' => $record->id, 'original_name' => 'receipt.pdf'])
        ->and($log->changes)->not->toHaveKey('path');
});

it('reads the type from the content', function (string $name, Closure $content, string $mime) {
    $workspace = workspaceWithRecords();

    upload($workspace->owner, $workspace, recordOf($workspace), ['file' => UploadedFile::fake()->createWithContent($name, $content())])
        ->assertCreated()->assertContract()->assertJsonPath('data.mime', $mime);
})->with([
    'jpeg' => ['a.jpg', fn () => imageContent('imagejpeg'), 'image/jpeg'],
    'png' => ['a.png', fn () => imageContent('imagepng'), 'image/png'],
    'webp under the wrong name' => ['a.jpg', fn () => imageContent('imagewebp'), 'image/webp'],
    'heic' => ['a.heic', fn () => pack('N', 24).'ftypheic'.pack('N', 0).'mif1heic'.str_repeat("\0", 60), 'image/heic'],
    'heif' => ['a.heif', fn () => pack('N', 24).'ftypmif1'.pack('N', 0).'mif1heic'.str_repeat("\0", 60), 'image/heif'],
    'pdf without an ending' => ['scan', fn () => "%PDF-1.7\n", 'application/pdf'],
    'docx' => ['a.docx', fn () => officeContent(['word/document.xml' => DOCX_MAIN]), 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
    'docx with its parts in another order' => ['a.docx', fn () => zipContent(['word/document.xml' => '<d/>', '[Content_Types].xml' => '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/word/document.xml" ContentType="'.DOCX_MAIN.'"/></Types>']), 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
    'docx from Word for the web' => ['a.docx', fn () => officeContent(['word/document2.xml' => DOCX_MAIN, 'word/styles2.xml' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml']), 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
    'docx that declares its type by the ending' => ['a.docx', fn () => officeContent([], ['word/document.xml' => '<d/>'], '<Default Extension="xml" ContentType="'.DOCX_MAIN.'"/>'), 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
    'xlsx' => ['a.xlsx', fn () => officeContent(['xl/workbook.xml' => XLSX_MAIN], ['xl/printerSettings/printerSettings1.bin' => 'x'], '<Default Extension="bin" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.printerSettings"/>'), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
    'csv' => ['a.CSV', fn () => "date,amount\n2027-01-01,5\n", 'text/csv'],
    'csv from an Arabic Windows' => ['a.csv', fn () => "id;name\n1;\xE3\xD1\xCD\xC8\xC7\n", 'text/csv'],
    'text' => ['a.txt', fn () => "مرحبا بكم\n", 'text/plain'],
    'text named html' => ['a.html', fn () => "hello\n", 'text/plain'],
]);

it('refuses files that are not on the list, whatever they claim to be', function (string $name, Closure $content) {
    $workspace = workspaceWithRecords();
    $file = UploadedFile::fake()->createWithContent($name, $content())->mimeType('image/png');

    upload($workspace->owner, $workspace, recordOf($workspace), ['file' => $file])->assertValidationFailed(['file'])->assertContract();

    expect(Storage::disk('local')->allFiles())->toBe([])->and(storedBytes($workspace))->toBe(0);
})->with([
    'html named png' => ['a.png', fn () => '<!DOCTYPE html><html><script>alert(1)</script></html>'],
    'script named txt' => ['a.txt', fn () => '<script>alert(1)</script>'],
    'svg' => ['a.svg', fn () => '<svg xmlns="http://www.w3.org/2000/svg"><script/></svg>'],
    'svg named jpg' => ['a.jpg', fn () => '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"/>'],
    'php' => ['a.txt', fn () => '<?php echo 1;'],
    'program' => ['a.pdf', fn () => "\x7fELF\2\1\1".str_repeat("\0", 60)],
    'zip named docx' => ['a.docx', fn () => zipContent(['notes.txt' => 'hello'])],
    'docx with macros' => ['a.docx', fn () => officeContent(['word/document.xml' => DOCX_MAIN], ['word/vbaProject.bin' => 'x'])],
    'docx with macros under another name' => ['a.docx', fn () => officeContent(['word/document.xml' => DOCX_MAIN, 'word/theme.bin' => 'application/vnd.ms-office.vbaProject'])],
    'docm named docx' => ['a.docx', fn () => officeContent(['word/document.xml' => 'application/vnd.ms-word.document.macroEnabled.main+xml'])],
    'xlsm named xlsx' => ['a.xlsx', fn () => officeContent(['xl/workbook.xml' => 'application/vnd.ms-excel.sheet.macroEnabled.main+xml'])],
    'docx without the part it declares' => ['a.docx', fn () => zipContent(['[Content_Types].xml' => '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/word/document.xml" ContentType="'.DOCX_MAIN.'"/></Types>', 'word/other.xml' => '<d/>'])],
    'docx with broken types' => ['a.docx', fn () => zipContent(['[Content_Types].xml' => '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/word/document.xml" ContentType="'.DOCX_MAIN.'"/><Broken', 'word/document.xml' => '<d/>'])],
    'docx with empty types' => ['a.docx', fn () => zipContent(['[Content_Types].xml' => '', 'word/document.xml' => '<d/>'])],
    'docx with entities' => ['a.docx', fn () => zipContent(['[Content_Types].xml' => '<!DOCTYPE Types [<!ENTITY a "x"><!ENTITY e SYSTEM "file:///etc/passwd">]><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/word/document.xml" ContentType="'.DOCX_MAIN.'"/>&e;</Types>', 'word/document.xml' => '<d/>'])],
    // 40 MB of spaces in 40 KB.
    'zip bomb' => ['a.docx', fn () => officeContent(['word/document.xml' => DOCX_MAIN], defaults: str_repeat(' ', 40 * 1024 * 1024))],
    'broken zip' => ['a.xlsx', fn () => "PK\x03\x04".str_repeat("\0", 30)],
    'empty' => ['a.txt', fn () => ''],
]);

it('refuses a file over the limit, and takes one of exactly the limit', function () {
    config(['attachments.max_bytes' => 2 * 1024 * 1024]);
    $workspace = workspaceWithRecords();
    $record = recordOf($workspace);

    $response = upload($workspace->owner, $workspace, $record, ['file' => pdfFile(bytes: 2 * 1024 * 1024 + 1)])->assertValidationFailed(['file'])->assertContract();
    expect($response->json('error.details.fields.file.0'))->toContain('2 ');

    upload($workspace->owner, $workspace, $record, ['file' => pdfFile(bytes: 2 * 1024 * 1024)])->assertCreated();
});

it('answers a file the server itself cut off', function () {
    $workspace = workspaceWithRecords();
    $file = new UploadedFile((string) tempnam(sys_get_temp_dir(), 'up'), 'a.pdf', 'application/pdf', UPLOAD_ERR_INI_SIZE, true);

    upload($workspace->owner, $workspace, recordOf($workspace), ['file' => $file])->assertValidationFailed(['file'])->assertContract();
    Tenants::as($this, $workspace->owner, $workspace)
        ->call('POST', '/api/v1/attachments', server: ['CONTENT_LENGTH' => 10 ** 12, 'HTTP_ACCEPT' => 'application/json'])
        ->assertApiError(413, 'payload_too_large')->assertContract();
});

it('validates the other fields', function (array $data, string $field) {
    $workspace = workspaceWithRecords();

    upload($workspace->owner, $workspace, recordOf($workspace), $data)->assertValidationFailed([$field])->assertContract();
})->with([
    [['file' => null], 'file'],
    [['file' => 'not a file'], 'file'],
    [['kind' => null], 'kind'],
    [['kind' => 'photo'], 'kind'],
    [['attachable_type' => null], 'attachable_type'],
    [['attachable_type' => 'transaction_of_tomorrow'], 'attachable_type'],
    [['attachable_type' => 'App\\Modules\\Auth\\Models\\User'], 'attachable_type'],
    [['attachable_id' => null], 'attachable_id'],
    [['attachable_id' => "' or 1=1"], 'attachable_id'],
    [['expires_on' => '31/05/2028'], 'expires_on'],
    [['expires_on' => '2027-02-30'], 'expires_on'],
    [['expires_on' => '0000-01-01'], 'expires_on'],
]);

it('cleans the original name', function (string $given, string $shown) {
    $workspace = workspaceWithRecords();
    $record = recordOf($workspace);

    // Straight to the Action: PHP drops the folders of an uploaded name by itself.
    $attachment = Tenants::within($workspace, fn () => app(AddAttachment::class)->handle($record, pdfFile(), $given, 'other', $workspace->owner_id), $workspace->owner);

    expect(Tenants::within($workspace, fn () => $attachment->fresh()?->original_name))->toBe($shown);
})->with([
    ['../../etc/passwd', 'passwd'],
    ['C:\\Users\\mona\\فاتورة.pdf', 'فاتورة.pdf'],
    ["a\0b\r\nc.pdf", 'abc.pdf'],
    ["invoice\u{202E}fdp.exe", 'invoicefdp.exe'],
    ["\xFFbad.pdf", '?bad.pdf'],
    ['..', 'file'],
    ['   ', 'file'],
    [str_repeat('ا', 300).'.pdf', str_repeat('ا', 251).'.pdf'],
]);

it('stops at the storage of the plan and counts nothing for a refused file', function () {
    $workspace = workspaceWithRecords();
    Features::plan($workspace, limits: ['storage_bytes' => 250]);
    $record = recordOf($workspace);

    upload($workspace->owner, $workspace, $record)->assertCreated();
    upload($workspace->owner, $workspace, $record)->assertCreated();
    upload($workspace->owner, $workspace, $record)->assertApiError(429, 'quota_exceeded')->assertContract()
        ->assertJsonPath('error.details', ['metric' => 'storage_bytes', 'resets_on' => null]);

    expect(storedBytes($workspace))->toBe(200)
        ->and(Storage::disk('local')->allFiles())->toHaveCount(2)
        ->and(Tenants::within($workspace, fn () => Attachment::query()->count()))->toBe(2);
});

it('does not write a file to the disk the plan has no room for', function () {
    $workspace = workspaceWithRecords();
    Features::plan($workspace, limits: ['storage_bytes' => 99]);
    $record = recordOf($workspace);
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldNotReceive('putFileAs');
    Storage::set('local', $disk);

    upload($workspace->owner, $workspace, $record)->assertApiError(429, 'quota_exceeded')->assertContract();

    expect(storedBytes($workspace))->toBe(0);
});

it('takes so many uploads a minute from one user, and counts nobody else for it', function () {
    config(['attachments.uploads_per_minute' => 2]);
    $workspace = workspaceWithRecords();
    $record = recordOf($workspace);
    $admin = Tenants::member($workspace, Role::ADMIN);

    upload($workspace->owner, $workspace, $record)->assertCreated();
    // A refused file counts too.
    upload($workspace->owner, $workspace, $record, ['kind' => 'photo'])->assertStatus(422);
    $response = upload($workspace->owner, $workspace, $record)->assertApiError(429, 'rate_limited')->assertContract();
    expect($response->json('error.details.retry_after'))->toBeGreaterThan(0);

    upload($admin, $workspace, $record)->assertCreated();
    $this->travel(61)->seconds();
    upload($workspace->owner, $workspace, $record)->assertCreated();
});

it('gives the storage back and removes the file when saving fails', function () {
    $workspace = workspaceWithRecords();
    $record = recordOf($workspace);
    Attachment::creating(fn () => throw new RuntimeException('The database went away.'));

    upload($workspace->owner, $workspace, $record)->assertApiError(500, 'server_error');

    expect(storedBytes($workspace))->toBe(0)->and(Storage::disk('local')->allFiles())->toBe([]);
    Attachment::flushEventListeners();
});

it('removes the file when a transaction around the upload is rolled back', function () {
    $workspace = workspaceWithRecords();
    $record = recordOf($workspace);

    Tenants::within($workspace, function () use ($record, $workspace) {
        expect(fn () => DB::transaction(function () use ($record, $workspace) {
            app(AddAttachment::class)->handle($record, pdfFile(), 'a.pdf', 'other', $workspace->owner_id);
            expect(Storage::disk('local')->allFiles())->toHaveCount(1);
            throw new RuntimeException('Something later failed.');
        }))->toThrow(RuntimeException::class);
    }, $workspace->owner);

    expect(storedBytes($workspace))->toBe(0)->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('answers 503 and keeps nothing when the disk does not take the file', function () {
    $workspace = workspaceWithRecords();
    $record = recordOf($workspace);
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('putFileAs')->once()->andReturn(false);
    $disk->shouldReceive('delete')->once()->andReturn(true);
    Storage::set('local', $disk);

    upload($workspace->owner, $workspace, $record)->assertApiError(503, 'service_unavailable')->assertContract();

    expect(storedBytes($workspace))->toBe(0)->and(Tenants::within($workspace, fn () => Attachment::query()->count()))->toBe(0);
});

it('does not attach to a record that was deleted for good meanwhile', function () {
    $workspace = workspaceWithRecords();
    $record = recordOf($workspace);

    Tenants::within($workspace, function () use ($record, $workspace) {
        DB::table('attachments_test_records')->delete();
        expect(fn () => app(AddAttachment::class)->handle($record, pdfFile(), 'a.pdf', 'other', $workspace->owner_id))->toThrow(ApiException::class);
    }, $workspace->owner);

    expect(Storage::disk('local')->allFiles())->toBe([])->and(storedBytes($workspace))->toBe(0);
});
