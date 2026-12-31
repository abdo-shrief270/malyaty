<?php

use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Policies\ModulePolicy;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Kernel\Testing\TenantFixtureTable;
use App\Modules\Kernel\Tests\Fixtures\Modules\Notes\Models\Note;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Str;

function policyUser(string $id): Authenticatable
{
    $user = new class extends Authenticatable
    {
        public $incrementing = false;

        protected $keyType = 'string';
    };
    $user->forceFill(['id' => $id]);

    return $user;
}

beforeEach(function () {
    TenantFixtureTable::create();
    $this->context = app(WorkspaceContext::class);
    $this->workspace = strtolower((string) Str::ulid());
    $this->context->bindId($this->workspace);
    $this->policy = new class extends ModulePolicy
    {
        protected function module(): string
        {
            return 'kernel_notes';
        }
    };
    $this->me = policyUser('01hz000000000000000000me01');
    $this->mine = Note::query()->create(['title' => 'Mine', 'created_by' => $this->me->id]);
    $this->theirs = Note::query()->create(['title' => 'Theirs', 'created_by' => '01hz0000000000000000them01']);
});

it('checks the permission keys of the acting member', function () {
    $this->context->actingAs($this->me->id, 'viewer', ['kernel_notes.view']);

    expect($this->policy->viewAny($this->me))->toBeTrue()
        ->and($this->policy->view($this->me, $this->theirs))->toBeTrue()
        ->and($this->policy->create($this->me))->toBeFalse()
        ->and($this->policy->update($this->me, $this->mine))->toBeFalse()
        ->and($this->policy->delete($this->me, $this->mine))->toBeFalse()
        ->and($this->policy->export($this->me))->toBeFalse()
        ->and($this->policy->approve($this->me, $this->mine))->toBeFalse();
});

it('lets a member change own rows, and every row only with manage', function () {
    $this->context->actingAs($this->me->id, 'member', ['kernel_notes.view', 'kernel_notes.create', 'kernel_notes.update', 'kernel_notes.delete']);

    expect($this->policy->create($this->me))->toBeTrue()
        ->and($this->policy->update($this->me, $this->mine))->toBeTrue()
        ->and($this->policy->delete($this->me, $this->mine))->toBeTrue()
        ->and($this->policy->update($this->me, $this->theirs))->toBeFalse()
        ->and($this->policy->delete($this->me, $this->theirs))->toBeFalse();

    $this->context->actingAs($this->me->id, 'admin', ['kernel_notes.view', 'kernel_notes.update', 'kernel_notes.delete', 'kernel_notes.manage']);

    expect($this->policy->update($this->me, $this->theirs))->toBeTrue()
        ->and($this->policy->delete($this->me, $this->theirs))->toBeTrue()
        ->and($this->policy->manage($this->me))->toBeTrue();
});

it('treats a row without a known owner as nobody\'s: changing it needs manage', function () {
    $imported = Note::query()->create(['title' => 'Imported', 'created_by' => null]);
    $this->context->actingAs($this->me->id, 'member', ['kernel_notes.view', 'kernel_notes.update', 'kernel_notes.delete']);

    expect($this->policy->view($this->me, $imported))->toBeTrue()
        ->and($this->policy->update($this->me, $imported))->toBeFalse()
        ->and($this->policy->delete($this->me, $imported))->toBeFalse();

    $this->context->actingAs($this->me->id, 'admin', ['kernel_notes.view', 'kernel_notes.update', 'kernel_notes.delete', 'kernel_notes.manage']);
    expect($this->policy->update($this->me, $imported))->toBeTrue()->and($this->policy->delete($this->me, $imported))->toBeTrue();
});

it('counts a row as private when it cannot tell', function () {
    $private = Note::query()->create(['title' => 'Private', 'visibility' => 'private', 'owner_user_id' => '01hz0000000000000000them01']);
    $this->context->actingAs($this->me->id, 'member', ['kernel_notes.view']);

    // Loaded without the column that says who may see it.
    $partial = Note::query()->select(['id', 'workspace_id', 'title'])->findOrFail($private->id);

    expect($partial->isVisibleTo($this->me->id))->toBeFalse()
        ->and($this->policy->view($this->me, $partial))->toBeFalse()
        ->and($this->mine->fresh()->isVisibleTo($this->me->id))->toBeTrue();
});

it('never reaches a row another member keeps private, or a row of another workspace', function () {
    $private = Note::query()->create(['title' => 'Private', 'visibility' => 'private', 'owner_user_id' => '01hz0000000000000000them01']);
    $ownPrivate = Note::query()->create(['title' => 'My private', 'visibility' => 'private', 'owner_user_id' => $this->me->id]);
    $elsewhere = $this->context->runAs(strtolower((string) Str::ulid()), fn () => Note::query()->create(['title' => 'Elsewhere']));
    $this->context->actingAs($this->me->id, 'owner', ['kernel_notes.view', 'kernel_notes.update', 'kernel_notes.delete', 'kernel_notes.manage', 'kernel_notes.approve']);

    expect($this->policy->view($this->me, $private))->toBeFalse()
        ->and($this->policy->update($this->me, $private))->toBeFalse()
        ->and($this->policy->delete($this->me, $private))->toBeFalse()
        ->and($this->policy->approve($this->me, $private))->toBeFalse()
        ->and($this->policy->view($this->me, $ownPrivate))->toBeTrue()
        ->and($this->policy->view($this->me, $elsewhere))->toBeFalse()
        ->and($this->policy->update($this->me, $elsewhere))->toBeFalse();
});

it('stops with 403 forbidden when a permission is missing', function () {
    $this->context->actingAs($this->me->id, 'viewer', ['kernel_notes.view']);

    $this->context->authorize('kernel_notes.view');

    expect(fn () => $this->context->authorize('kernel_notes.manage'))
        ->toThrow(fn (ApiException $e) => expect($e->status)->toBe(403)->and($e->errorCode)->toBe('forbidden'));
});
