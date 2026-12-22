<?php

require_once __DIR__.'/Helpers.php';

use App\Modules\Attachments\Actions\DeleteAttachment;
use App\Modules\Attachments\Actions\DeleteRecordAttachments;
use App\Modules\Attachments\Models\Attachment;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    setUpAttachments();
    $this->workspace = workspaceWithRecords();
    $this->record = recordOf($this->workspace);
});

it('deletes the row, the file and the used storage', function () {
    $id = upload($this->workspace->owner, $this->workspace, $this->record)->json('data.id');
    upload($this->workspace->owner, $this->workspace, $this->record, ['file' => pdfFile(bytes: 30)])->assertCreated();
    $client = Tenants::as($this, $this->workspace->owner, $this->workspace);

    $client->deleteJson("/api/v1/attachments/{$id}")->assertNoContent()->assertContract();
    $client->deleteJson("/api/v1/attachments/{$id}")->assertApiError(404, 'not_found')->assertContract();

    expect(storedBytes($this->workspace))->toBe(30)->and(Storage::disk('local')->allFiles())->toHaveCount(1);
    $log = Tenants::within($this->workspace, fn () => ActivityLog::query()->where('action', 'attachment.deleted')->sole());
    expect($log->changes)->toMatchArray(['attachable_id' => $this->record->id, 'original_name' => 'receipt.pdf', 'size' => 100]);
});

it('gives the storage back once when two requests delete the same file', function () {
    upload($this->workspace->owner, $this->workspace, $this->record);
    upload($this->workspace->owner, $this->workspace, $this->record);

    Tenants::within($this->workspace, function () {
        // Both have read the row before either deletes it.
        [$one, $two] = [Attachment::query()->orderBy('id')->firstOrFail(), Attachment::query()->orderBy('id')->firstOrFail()];
        app(DeleteAttachment::class)->handle($one);
        expect(fn () => app(DeleteAttachment::class)->handle($two))->toThrow(ApiException::class);
    }, $this->workspace->owner);

    expect(storedBytes($this->workspace))->toBe(100);
});

it('keeps the file until the database has committed', function () {
    upload($this->workspace->owner, $this->workspace, $this->record);

    Tenants::within($this->workspace, function () {
        expect(fn () => DB::transaction(function () {
            app(DeleteAttachment::class)->handle(Attachment::query()->sole());
            expect(Storage::disk('local')->allFiles())->toHaveCount(1);
            throw new RuntimeException('Something later failed.');
        }))->toThrow(RuntimeException::class);
        expect(Attachment::query()->count())->toBe(1);
    }, $this->workspace->owner);

    expect(storedBytes($this->workspace))->toBe(100)->and(Storage::disk('local')->allFiles())->toHaveCount(1);
});

it('deletes every file of a record that goes for good, also from the bin', function (bool $inTheBin) {
    $kept = recordOf($this->workspace);
    upload($this->workspace->owner, $this->workspace, $kept)->assertCreated();
    upload($this->workspace->owner, $this->workspace, $this->record)->assertCreated();
    upload($this->workspace->owner, $this->workspace, $this->record)->assertCreated();

    Tenants::within($this->workspace, function () use ($inTheBin, $kept) {
        if ($inTheBin) {
            $this->record->delete();
        }
        $count = DB::transaction(function () {
            $count = app(DeleteRecordAttachments::class)->handle($this->record);
            $this->record->forceDelete();

            return $count;
        });

        expect($count)->toBe(2)->and(Attachment::query()->pluck('attachable_id')->all())->toBe([$kept->id]);
    }, $this->workspace->owner);

    expect(storedBytes($this->workspace))->toBe(100)->and(Storage::disk('local')->allFiles())->toHaveCount(1);
})->with([false, true]);

it('prunes files without a row, once they are old enough to be nobody\'s upload', function () {
    upload($this->workspace->owner, $this->workspace, $this->record)->assertCreated();
    $disk = Storage::disk('local');
    $known = $disk->allFiles()[0];
    $gone = 'attachments/'.Str::lower((string) Str::ulid()).'/old.pdf';
    $orphan = "attachments/{$this->workspace->id}/orphan.pdf";
    $fresh = "attachments/{$this->workspace->id}/fresh.pdf";
    foreach ([$gone, $orphan, $fresh, 'exports/other.pdf'] as $path) {
        $disk->put($path, 'x');
    }
    foreach ([$known, $gone, $orphan, 'exports/other.pdf'] as $path) {
        touch($disk->path($path), now()->subDays(2)->getTimestamp());
    }

    $this->artisan('attachments:prune-files', ['--dry-run' => true])->expectsOutputToContain($orphan)->assertSuccessful();
    expect($disk->exists($orphan))->toBeTrue();

    $this->artisan('attachments:prune-files')->assertSuccessful();
    expect($disk->allFiles())->toEqualCanonicalizing([$known, $fresh, 'exports/other.pdf']);
});
