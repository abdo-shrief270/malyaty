<?php

require_once __DIR__.'/Helpers.php';

use App\Modules\Attachments\Actions\RaiseExpiryReminders;
use App\Modules\Attachments\Http\Resources\AttachmentResource;
use App\Modules\Attachments\Models\Attachment;
use App\Modules\Attachments\Support\AttachableTypes;
use App\Modules\Attachments\Tests\Fixtures\Models\Record;
use App\Modules\Auth\Models\User;
use App\Modules\Entitlements\Models\ModulePause;
use App\Modules\Entitlements\Support\WorkspaceEntitlements;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

beforeEach(fn () => setUpAttachments());

it('lets the member who may change the record add and delete, and the others only look', function () {
    $workspace = workspaceWithRecords();
    $member = Tenants::member($workspace, Role::MEMBER);
    $colleague = Tenants::member($workspace, Role::MEMBER);
    $viewer = Tenants::member($workspace, Role::VIEWER);
    $admin = Tenants::member($workspace, Role::ADMIN);
    $record = recordOf($workspace, $member);

    $id = upload($member, $workspace, $record)->assertCreated()->json('data.id');

    foreach ([$colleague, $viewer] as $user) {
        upload($user, $workspace, $record)->assertApiError(403, 'forbidden')->assertContract();
        Tenants::as($this, $user, $workspace)->getJson("/api/v1/attachments/{$id}")->assertOk()->assertContract();
        Tenants::as($this, $user, $workspace)->deleteJson("/api/v1/attachments/{$id}")->assertApiError(403, 'forbidden')->assertContract();
    }

    // An admin manages the records of everybody, so also their files.
    $second = upload($admin, $workspace, $record)->assertCreated()->json('data.id');
    // The record's owner deletes what the admin uploaded: the record counts, not the uploader.
    Tenants::as($this, $member, $workspace)->deleteJson("/api/v1/attachments/{$second}")->assertNoContent()->assertContract();
    Tenants::as($this, $admin, $workspace)->deleteJson("/api/v1/attachments/{$id}")->assertNoContent();
});

it('needs the key of this module and the right on the record, both', function (array $permissions, int $see, int $add, int $delete) {
    $workspace = workspaceWithRecords();
    $user = Tenants::member($workspace, Tenants::role($workspace, 'Custom', $permissions));
    $record = recordOf($workspace, $user);
    $id = upload($workspace->owner, $workspace, $record)->json('data.id');

    Tenants::as($this, $user, $workspace)->getJson("/api/v1/attachments/{$id}")->assertStatus($see)->assertContract();
    upload($user, $workspace, $record)->assertStatus($add)->assertContract();
    Tenants::as($this, $user, $workspace)->deleteJson("/api/v1/attachments/{$id}")->assertStatus($delete)->assertContract();
})->with([
    'all' => [['fx_records.view', 'fx_records.update', 'attachments.view', 'attachments.create', 'attachments.delete'], 200, 201, 204],
    'no key here' => [['fx_records.view', 'fx_records.update'], 403, 403, 403],
    'sees the record only' => [['fx_records.view', 'attachments.view', 'attachments.create', 'attachments.delete'], 200, 403, 403],
    'cannot see the record' => [['fx_records.update', 'attachments.view', 'attachments.create', 'attachments.delete'], 404, 422, 404],
]);

it('keeps the files of a private record from everybody else', function () {
    $workspace = workspaceWithRecords();
    $member = Tenants::member($workspace, Role::MEMBER);
    $record = recordOf($workspace, $member, private: true);
    $id = upload($member, $workspace, $record)->assertCreated()->json('data.id');
    Tenants::as($this, $member, $workspace)->getJson("/api/v1/attachments/{$id}")->assertOk();

    // The owner of the workspace too, and with the answers a record that does not exist gives.
    $nowhere = Str::lower((string) Str::ulid());
    $refused = upload($workspace->owner, $workspace, $record)->assertValidationFailed(['attachable_id'])->assertContract()->json();
    expect(upload($workspace->owner, $workspace, $nowhere)->assertStatus(422)->json())->toBe($refused);

    $client = Tenants::as($this, $workspace->owner, $workspace);
    $hidden = $client->getJson("/api/v1/attachments/{$id}")->assertApiError(404, 'not_found')->assertContract()->json();
    expect($client->getJson("/api/v1/attachments/{$nowhere}")->assertStatus(404)->json())->toBe($hidden);
    $client->deleteJson("/api/v1/attachments/{$id}")->assertApiError(404, 'not_found')->assertContract();

    Tenants::as($this, $member, $workspace)->deleteJson("/api/v1/attachments/{$id}")->assertNoContent();
    Tenants::within($workspace, function () use ($member, $workspace) {
        $entries = ActivityLog::query()->where('action', 'like', 'attachment.%');
        expect($entries->pluck('private_to')->all())->toBe([$member->id, $member->id])
            ->and($entries->clone()->visibleTo($workspace->owner_id)->count())->toBe(0);
    });
});

it('keeps two workspaces apart', function () {
    $first = workspaceWithRecords();
    $second = workspaceWithRecords();
    $record = recordOf($first);
    $id = upload($first->owner, $first, $record)->json('data.id');

    // Also for somebody who is a member of both and names the wrong one.
    Tenants::member($first, Role::ADMIN, $second->owner);
    foreach (['getJson', 'deleteJson'] as $method) {
        Tenants::as($this, $second->owner, $second)->{$method}("/api/v1/attachments/{$id}")->assertApiError(404, 'not_found')->assertContract();
    }
    upload($second->owner, $second, $record)->assertValidationFailed(['attachable_id']);
    Tenants::as($this, User::factory()->create(), $first)->getJson("/api/v1/attachments/{$id}")->assertApiError(403, 'workspace_forbidden')->assertContract();

    expect(storedBytes($first))->toBe(100)->and(storedBytes($second))->toBe(0);
});

it('needs somebody signed in', function () {
    $id = Str::lower((string) Str::ulid());

    $this->postJson('/api/v1/attachments')->assertApiError(401, 'unauthenticated')->assertContract();
    $this->getJson("/api/v1/attachments/{$id}")->assertApiError(401, 'unauthenticated')->assertContract();
    $this->deleteJson("/api/v1/attachments/{$id}")->assertApiError(401, 'unauthenticated')->assertContract();
});

it('puts the files out of reach with their record or its module', function () {
    $workspace = workspaceWithRecords();
    $record = recordOf($workspace);
    $id = upload($workspace->owner, $workspace, $record)->json('data.id');
    $client = Tenants::as($this, $workspace->owner, $workspace);

    Features::disable($workspace, 'fx_records');
    $client->getJson("/api/v1/attachments/{$id}")->assertApiError(404, 'not_found');
    upload($workspace->owner, $workspace, $record)->assertValidationFailed(['attachable_id']);

    Features::enable($workspace, 'fx_records');
    $client->getJson("/api/v1/attachments/{$id}")->assertOk();

    // In the bin and back.
    Tenants::within($workspace, fn () => $record->delete());
    $client->getJson("/api/v1/attachments/{$id}")->assertApiError(404, 'not_found');
    Tenants::within($workspace, fn () => $record->restore());
    $client->getJson("/api/v1/attachments/{$id}")->assertOk();
});

it('holds the files up with the paused module of their record, for people only', function () {
    $workspace = workspaceWithRecords();
    $member = Tenants::member($workspace, Role::MEMBER);
    $record = recordOf($workspace, $member, private: true);
    $file = upload($member, $workspace, $record, ['expires_on' => now()->addDays(3)->toDateString()])->assertCreated()->json('data');
    $onOther = upload($workspace->owner, $workspace, recordOf($workspace))->json('data.id');
    $client = Tenants::as($this, $member, $workspace)->withHeader('Accept-Language', 'en');
    $pause = ModulePause::query()->create(['module_key' => 'fx_records', 'message_en' => 'Back at noon', 'paused_at' => now()]);
    app(WorkspaceEntitlements::class)->forget();

    $answers = [
        $client->getJson("/api/v1/attachments/{$file['id']}"), $client->deleteJson("/api/v1/attachments/{$file['id']}"),
        upload($member, $workspace, $record), $client->getJson("/api/v1/attachments/{$onOther}"), $this->get($file['download_url'], ['Accept-Language' => 'en']),
    ];
    foreach ($answers as $answer) {
        $answer->assertApiError(503, 'module_paused')->assertContract()->assertJsonPath('error.message', 'Back at noon')
            ->assertJsonPath('error.details', ['module' => 'fx_records', 'message' => 'Back at noon']);
    }
    // It does not say that there is something the member may not see.
    Tenants::as($this, $workspace->owner, $workspace)->getJson("/api/v1/attachments/{$file['id']}")->assertApiError(404, 'not_found');
    upload($workspace->owner, $workspace, $record)->assertValidationFailed(['attachable_id']);

    // The copy of somebody's data has their files all the same, and the reminder goes out.
    Tenants::within($workspace, function () use ($member, $file): void {
        expect(Gate::forUser($member)->allows('view', Attachment::query()->findOrFail($file['id'])))->toBeTrue()
            ->and(app(RaiseExpiryReminders::class)->handle())->toBe(1);
    }, as: $member);

    $pause->delete();
    app(WorkspaceEntitlements::class)->forget();
    $this->get($file['download_url'])->assertOk();
    Tenants::as($this, $member, $workspace)->deleteJson("/api/v1/attachments/{$file['id']}")->assertNoContent();
});

it('gives the files of a record to the module that shows it', function () {
    $workspace = workspaceWithRecords();
    $record = recordOf($workspace);
    $ids = [upload($workspace->owner, $workspace, $record)->json('data.id'), upload($workspace->owner, $workspace, $record)->json('data.id')];
    recordOf($workspace);

    $files = Tenants::within($workspace, fn () => AttachmentResource::ofRecord($record)->resolve(), $workspace->owner);
    expect(array_column($files, 'id'))->toBe($ids)->and($files[0])->toHaveKeys(['original_name', 'download_url']);

    Tenants::within($workspace, function () {
        expect(Record::query()->with('attachments')->orderBy('id')->get()->map(fn (Record $record) => $record->attachments->count())->all())->toBe([2, 0]);
    });

    $user = Tenants::member($workspace, Tenants::role($workspace, 'No files', ['fx_records.view']));
    expect(Tenants::within($workspace, fn () => AttachmentResource::ofRecord($record)->resolve(), $user))->toBe([]);
});

it('takes only sound registrations', function () {
    $types = app(AttachableTypes::class);
    $types->register('fx_record', Record::class, 'fx_records');

    expect($types->aliases())->toContain('fx_record')
        ->and(fn () => $types->register('Fx-Record', Record::class, 'fx_records'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $types->register('user', User::class, 'auth'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $types->register('fx_record', Attachment::class, 'attachments'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $types->aliasOf(new User))->toThrow(InvalidArgumentException::class);
});

it('has row-level security under the scope', function () {
    $first = workspaceWithRecords();
    $second = workspaceWithRecords();
    upload($first->owner, $first, recordOf($first))->assertCreated();
    $context = app(WorkspaceContext::class);
    $row = (array) $context->runAs($first, fn () => DB::table('attachments')->first());
    RestrictedDatabaseRole::assume();

    $flags = DB::selectOne("select relrowsecurity, relforcerowsecurity from pg_class where relname = 'attachments'");
    expect($flags->relrowsecurity)->toBeTrue()->and($flags->relforcerowsecurity)->toBeTrue()
        ->and(DB::table('attachments')->count())->toBe(0);

    $context->runAs($first, fn () => expect(DB::table('attachments')->count())->toBe(1));
    $context->runAs($second, function () use ($row) {
        expect(DB::table('attachments')->count())->toBe(0)
            ->and(DB::table('attachments')->where('id', $row['id'])->update(['kind' => 'other']))->toBe(0)
            ->and(DB::table('attachments')->where('id', $row['id'])->delete())->toBe(0)
            ->and(fn () => DB::transaction(fn () => DB::table('attachments')->insert([...$row, 'id' => Str::lower((string) Str::ulid()), 'path' => 'x'])))->toThrow(QueryException::class);
    });
});
