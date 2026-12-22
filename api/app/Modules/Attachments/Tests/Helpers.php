<?php

use App\Modules\Attachments\Support\AttachableTypes;
use App\Modules\Attachments\Tests\Fixtures\Models\Record;
use App\Modules\Auth\Models\User;
use App\Modules\Entitlements\Models\UsageCounter;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Modules\Manifest;
use App\Modules\Kernel\Testing\TenantFixtureTable;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Pest\TestSuite;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/** A record type of a module that can be switched off, on a throwaway table, and an empty disk. */
function setUpAttachments(): void
{
    Storage::fake('local');
    TenantFixtureTable::create('attachments_test_records');
    Schema::table('attachments_test_records', fn (Blueprint $table) => $table->softDeletesTz());
    Features::register(Manifest::fromArray([
        'key' => 'fx_records',
        'permissions' => ['fx_records.view', 'fx_records.create', 'fx_records.update', 'fx_records.delete', 'fx_records.manage'],
    ], __DIR__, 'App\\Modules\\Attachments\\Tests\\Fixtures'));
    app(AttachableTypes::class)->register('fx_record', Record::class, 'fx_records');
}

/** @param  array<string, mixed>  $attributes */
function workspaceWithRecords(array $attributes = []): Workspace
{
    $workspace = Tenants::workspace(null, $attributes);
    Features::enable($workspace, 'fx_records');

    return $workspace;
}

/** A record made by the user, private to them or shared. */
function recordOf(Workspace $workspace, ?User $by = null, bool $private = false): Record
{
    $by ??= $workspace->owner;

    return Tenants::within($workspace, fn () => Record::query()->create([
        'title' => 'Fridge', 'created_by' => $by->id, 'owner_user_id' => $by->id, 'visibility' => $private ? 'private' : 'workspace',
    ]));
}

/**
 * @param  array<string, mixed>  $data
 * @return TestResponse<Response>
 */
function upload(User $user, Workspace $workspace, Record|string $record, array $data = []): TestResponse
{
    $test = TestSuite::getInstance()->test;
    assert($test instanceof TestCase);

    return Tenants::as($test, $user, $workspace)->post('/api/v1/attachments', array_filter([
        'file' => pdfFile(),
        'attachable_type' => 'fx_record',
        'attachable_id' => $record instanceof Record ? $record->id : $record,
        'kind' => 'receipt',
        ...$data,
    ], fn (mixed $value) => $value !== null), ['Accept' => 'application/json']);
}

function pdfFile(string $name = 'receipt.pdf', int $bytes = 100): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, str_pad("%PDF-1.4\n", $bytes, 'x'));
}

/** @param  array<string, string>  $parts */
function zipContent(array $parts): string
{
    $path = (string) tempnam(sys_get_temp_dir(), 'zip');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    foreach ($parts as $name => $content) {
        $zip->addFromString($name, $content);
    }
    $zip->close();
    $content = (string) file_get_contents($path);
    unlink($path);

    return $content;
}

function imageContent(string $function): string
{
    ob_start();
    $function(imagecreatetruecolor(4, 4));

    return (string) ob_get_clean();
}

function storedBytes(Workspace $workspace): int
{
    return Tenants::within($workspace, fn () => (int) UsageCounter::query()->where('metric', 'storage_bytes')->value('value'));
}
