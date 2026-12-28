<?php

use App\Modules\Attachments\Models\Attachment;
use App\Modules\Contacts\Actions\ChangeSettledAmount;
use App\Modules\Contacts\Events\DueCreated;
use App\Modules\Contacts\Events\DueSettled;
use App\Modules\Contacts\Models\Due;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    $this->workspace = Tenants::workspace(null, ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    $this->contact = contactOf($this->workspace);
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
    $this->make = fn (array $data = [], $user = null): string => ($this->client)($user)->postJson('/api/v1/dues', [...dueData($this->contact), ...$data])->assertCreated()->assertContract()->json('data.id');
    $this->settle = fn (string $id, int $amount, string $currency = 'EGP') => Tenants::within($this->workspace, fn () => app(ChangeSettledAmount::class)->handle(Due::query()->findOrFail($id), Money::of($amount, $currency)), as: $this->workspace->owner);
});

it('creates, shows, changes and deletes a due', function () {
    Carbon::setTestNow('2026-12-22 10:00:00');
    $created = ($this->client)()->postJson('/api/v1/dues', dueData($this->contact, 50000, 'EGP', ['due_on' => '2026-12-31', 'notes' => 'Said by phone', 'kind' => 'other']))->assertCreated()->assertContract();
    $id = $created->json('data.id');

    expect($created->json('data'))->toBe([
        'id' => $id, 'contact' => ['id' => $this->contact->id, 'name' => 'Ahmed'], 'direction' => 'receivable', 'kind' => 'other', 'title' => 'Dinner',
        'amount' => ['amount' => 50000, 'currency' => 'EGP'], 'settled' => ['amount' => 0, 'currency' => 'EGP'], 'waiting' => ['amount' => 0, 'currency' => 'EGP'], 'remaining' => ['amount' => 50000, 'currency' => 'EGP'],
        'due_on' => '2026-12-31', 'status' => 'open', 'is_overdue' => false, 'origin' => null, 'project_id' => null, 'notes' => 'Said by phone', 'attachments' => [], 'payments' => [],
        'can' => ['update' => true, 'cancel' => true, 'delete' => true, 'settle' => true], 'created_at' => '2026-12-22T10:00:00Z',
    ]);
    ($this->client)()->getJson("/api/v1/dues/{$id}")->assertOk()->assertContract()->assertJsonPath('data', $created->json('data'));

    $other = contactOf($this->workspace, 'Mona');
    ($this->client)()->patchJson("/api/v1/dues/{$id}", ['contact_id' => strtoupper($other->id), 'direction' => 'payable', 'title' => 'Lunch', 'amount' => ['amount' => 1500, 'currency' => 'KWD'], 'due_on' => null, 'notes' => null])->assertOk()->assertContract()
        ->assertJsonPath('data.contact', ['id' => $other->id, 'name' => 'Mona'])->assertJsonPath('data.direction', 'payable')->assertJsonPath('data.title', 'Lunch')
        ->assertJsonPath('data.amount', ['amount' => 1500, 'currency' => 'KWD'])->assertJsonPath('data.settled', ['amount' => 0, 'currency' => 'KWD'])
        ->assertJsonPath('data.due_on', null)->assertJsonPath('data.notes', null);
    // Read back from the database.
    ($this->client)()->getJson("/api/v1/dues/{$id}")->assertJsonPath('data.remaining', ['amount' => 1500, 'currency' => 'KWD']);

    ($this->client)()->deleteJson("/api/v1/dues/{$id}")->assertNoContent()->assertContract();
    ($this->client)()->getJson("/api/v1/dues/{$id}")->assertApiError(404, 'not_found')->assertContract();
    ($this->client)()->patchJson("/api/v1/dues/{$id}", ['title' => 'X'])->assertApiError(404, 'not_found');
    ($this->client)()->deleteJson("/api/v1/dues/{$id}")->assertApiError(404, 'not_found');
});

it('refuses bad input and stores nothing', function (array $data, string $field) {
    ($this->client)()->postJson('/api/v1/dues', [...dueData($this->contact), ...$data])->assertValidationFailed([$field])->assertContract();
    expect(Tenants::within($this->workspace, fn () => Due::query()->count()))->toBe(0);

    $id = ($this->make)();
    if ($field !== 'kind') {
        ($this->client)()->patchJson("/api/v1/dues/{$id}", $data)->assertValidationFailed([$field])->assertContract();
    }
})->with([
    'no contact' => [['contact_id' => null], 'contact_id'],
    'a contact that is no id' => [['contact_id' => 'x'], 'contact_id'],
    'a contact that does not exist' => [['contact_id' => '01jzzzzzzzzzzzzzzzzzzzzzzz'], 'contact_id'],
    'a direction' => [['direction' => 'sideways'], 'direction'],
    'no title' => [['title' => ' '], 'title'],
    'a long title' => [['title' => str_repeat('x', 151)], 'title'],
    'a control character' => [['title' => "a\0b"], 'title'],
    'nothing owed' => [['amount' => ['amount' => 0, 'currency' => 'EGP']], 'amount'],
    'less than nothing' => [['amount' => ['amount' => -5, 'currency' => 'EGP']], 'amount'],
    'a float' => [['amount' => ['amount' => 12.5, 'currency' => 'EGP']], 'amount'],
    'a number alone' => [['amount' => 1250], 'amount'],
    'more than anybody owes' => [['amount' => ['amount' => Due::MAX_AMOUNT + 1, 'currency' => 'EGP']], 'amount'],
    'a currency that does not exist' => [['amount' => ['amount' => 5, 'currency' => 'ZZZ']], 'amount.currency'],
    'no date' => [['due_on' => 'tomorrow'], 'due_on'],
    'a date that does not exist' => [['due_on' => '2026-02-30'], 'due_on'],
    'a mistyped year' => [['due_on' => '9999-12-31'], 'due_on'],
    'a null byte in the notes' => [['notes' => "a\0b"], 'notes'],
    'the kind of another module' => [['kind' => 'loan'], 'kind'],
]);

it('takes no contact of another workspace and none that is archived', function () {
    $theirs = contactOf(Tenants::workspace(), 'Theirs');
    $archived = contactOf($this->workspace, 'Old', ['is_archived' => true]);
    $id = ($this->make)();
    $answer = fn (string $contactId): array => ($this->client)()->postJson('/api/v1/dues', dueData($contactId))->assertValidationFailed(['contact_id'])->json();

    expect($answer($theirs->id))->toBe($answer('01jzzzzzzzzzzzzzzzzzzzzzzz'));
    $answer($archived->id);
    ($this->client)()->patchJson("/api/v1/dues/{$id}", ['contact_id' => $theirs->id])->assertValidationFailed(['contact_id'])->assertContract();
    ($this->client)()->patchJson("/api/v1/dues/{$id}", ['contact_id' => $archived->id])->assertValidationFailed(['contact_id'])->assertContract();

    // The contact it has may be archived meanwhile.
    ($this->client)()->patchJson("/api/v1/contacts/{$this->contact->id}", ['is_archived' => true])->assertOk();
    ($this->client)()->patchJson("/api/v1/dues/{$id}", ['contact_id' => $this->contact->id, 'title' => 'Still fine'])->assertOk()->assertJsonPath('data.title', 'Still fine');
});

it('cancels a due and opens it again', function () {
    $id = ($this->make)(['due_on' => '2020-01-01']);
    ($this->client)()->getJson("/api/v1/dues/{$id}")->assertJsonPath('data.is_overdue', true);

    ($this->client)()->patchJson("/api/v1/dues/{$id}", ['is_cancelled' => true])->assertOk()->assertContract()
        ->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.remaining.amount', 0)->assertJsonPath('data.is_overdue', false)->assertJsonPath('data.can.cancel', true);
    ($this->client)()->patchJson("/api/v1/dues/{$id}", ['title' => 'Forgiven'])->assertOk()->assertJsonPath('data.status', 'cancelled');
    ($this->client)()->patchJson("/api/v1/dues/{$id}", ['is_cancelled' => false])->assertOk()->assertJsonPath('data.status', 'open')->assertJsonPath('data.remaining.amount', 50000);
});

it('fixes who, which way and which currency once something is settled', function () {
    $id = ($this->make)();
    $other = contactOf($this->workspace, 'Mona');
    ($this->settle)($id, 20000);
    $patch = fn (array $data) => ($this->client)()->patchJson("/api/v1/dues/{$id}", $data)->assertContract();

    $patch([])->assertOk()->assertJsonPath('data.status', 'partial')->assertJsonPath('data.remaining.amount', 30000)->assertJsonPath('data.can', ['update' => true, 'cancel' => false, 'delete' => false, 'settle' => true]);
    $patch(['contact_id' => $other->id])->assertApiError(409, 'due_has_payments');
    $patch(['direction' => 'payable'])->assertApiError(409, 'due_has_payments');
    $patch(['amount' => ['amount' => 50000, 'currency' => 'USD']])->assertApiError(409, 'due_has_payments');
    $patch(['is_cancelled' => true])->assertApiError(409, 'due_has_payments');
    ($this->client)()->deleteJson("/api/v1/dues/{$id}")->assertApiError(409, 'due_has_payments')->assertContract();
    $patch(['amount' => ['amount' => 19999, 'currency' => 'EGP']])->assertValidationFailed(['amount']);

    // The same values are no change, and the rest is free.
    $patch(['contact_id' => $this->contact->id, 'direction' => 'receivable', 'is_cancelled' => false, 'title' => 'Dinner and tea', 'amount' => ['amount' => 60000, 'currency' => 'EGP']])
        ->assertOk()->assertJsonPath('data.remaining.amount', 40000)->assertJsonPath('data.status', 'partial');
});

it('settles a due when its amount is lowered to what was paid, and opens the rest when it is raised', function () {
    $id = ($this->make)();
    ($this->settle)($id, 20000);
    Event::fake([DueSettled::class]);

    ($this->client)()->patchJson("/api/v1/dues/{$id}", ['amount' => ['amount' => 20000, 'currency' => 'EGP']])->assertOk()->assertJsonPath('data.status', 'settled')->assertJsonPath('data.remaining.amount', 0);
    Event::assertDispatchedTimes(DueSettled::class, 1);
    ($this->client)()->patchJson("/api/v1/dues/{$id}", ['title' => 'Dinner, paid'])->assertOk()->assertJsonPath('data.status', 'settled');
    ($this->client)()->patchJson("/api/v1/dues/{$id}", ['amount' => ['amount' => 25000, 'currency' => 'EGP']])->assertOk()->assertJsonPath('data.status', 'partial')->assertJsonPath('data.remaining.amount', 5000);
    Event::assertDispatchedTimes(DueSettled::class, 1);
});

it('reads overdue in the timezone of the workspace', function () {
    $id = ($this->make)(['due_on' => '2026-12-22']);
    $isOverdue = fn () => ($this->client)()->getJson("/api/v1/dues/{$id}")->json('data.is_overdue');

    // 23:30 in Cairo, then half past midnight.
    Carbon::setTestNow('2026-12-22 21:30:00');
    expect($isOverdue())->toBeFalse();
    Carbon::setTestNow('2026-12-22 22:30:00');
    expect($isOverdue())->toBeTrue();
});

it('creates a due once for one idempotency key', function () {
    $send = fn () => ($this->client)()->withHeader('Idempotency-Key', 'due-1')->postJson('/api/v1/dues', dueData($this->contact))->assertCreated()->json('data.id');

    expect($send())->toBe($send())->and(Tenants::within($this->workspace, fn () => Due::query()->count()))->toBe(1);
    ($this->client)()->withHeader('Idempotency-Key', 'due-1')->postJson('/api/v1/dues', dueData($this->contact, 7))->assertApiError(422, 'idempotency_key_reused')->assertContract();
});

it('neither reads nor changes a due of another workspace', function () {
    $id = ($this->make)();
    $other = Tenants::workspace();
    $client = Tenants::as($this, $other->owner, $other);

    expect($client->getJson('/api/v1/dues')->json('data'))->toBe([])
        ->and($client->getJson("/api/v1/dues?filter[contact_id]={$this->contact->id}")->assertOk()->json('data'))->toBe([]);
    $client->getJson("/api/v1/dues/{$id}")->assertApiError(404, 'not_found')->assertContract();
    $client->patchJson("/api/v1/dues/{$id}", ['title' => 'Taken'])->assertApiError(404, 'not_found')->assertContract();
    $client->deleteJson("/api/v1/dues/{$id}")->assertApiError(404, 'not_found')->assertContract();

    expect(Tenants::within($this->workspace, fn () => Due::query()->findOrFail($id))->title)->toBe('Dinner');
});

it('lets a viewer read, a member change their own, and an admin change all', function () {
    $viewer = Tenants::member($this->workspace, Role::VIEWER);
    $member = Tenants::member($this->workspace);
    $admin = Tenants::member($this->workspace, Role::ADMIN);
    $shared = ($this->make)();
    $own = ($this->make)([], $member);

    ($this->client)($viewer)->getJson("/api/v1/dues/{$shared}")->assertOk()->assertJsonPath('data.can', ['update' => false, 'cancel' => false, 'delete' => false, 'settle' => false]);
    ($this->client)($viewer)->postJson('/api/v1/dues', dueData($this->contact))->assertApiError(403, 'forbidden')->assertContract();
    ($this->client)($viewer)->patchJson("/api/v1/dues/{$shared}", ['title' => 'X'])->assertApiError(403, 'forbidden')->assertContract();
    ($this->client)($viewer)->deleteJson("/api/v1/dues/{$shared}")->assertApiError(403, 'forbidden')->assertContract();

    ($this->client)($member)->patchJson("/api/v1/dues/{$shared}", ['title' => 'X'])->assertApiError(403, 'forbidden');
    ($this->client)($member)->deleteJson("/api/v1/dues/{$shared}")->assertApiError(403, 'forbidden');
    ($this->client)($member)->patchJson("/api/v1/dues/{$own}", ['title' => 'Still own'])->assertOk();
    ($this->client)($admin)->deleteJson("/api/v1/dues/{$own}")->assertNoContent();
});

it('keeps what is owed from a member who may see only contacts', function () {
    ($this->make)();
    $clerk = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Clerk', ['contacts.view', 'contacts.update']));

    ($this->client)($clerk)->getJson("/api/v1/contacts/{$this->contact->id}")->assertOk()->assertContract()->assertJsonPath('data.balance', null);
    ($this->client)($clerk)->getJson('/api/v1/contacts')->assertOk()->assertContract()->assertJsonPath('data.0.balance', null);
    ($this->client)($clerk)->getJson("/api/v1/contacts/{$this->contact->id}/balance")->assertApiError(403, 'forbidden')->assertContract();
    ($this->client)($clerk)->getJson('/api/v1/dues')->assertApiError(403, 'forbidden')->assertContract();
});

it('raises due.created after the commit', function () {
    $heard = [];
    Event::listen(DueCreated::class, function (DueCreated $event) use (&$heard) {
        $heard[] = [$event->workspaceId, $event->dueId, $event->contactId, $event->kind, $event->direction];
    });
    $id = ($this->make)();
    expect($heard)->toBe([[$this->workspace->id, $id, $this->contact->id, 'other', 'receivable']]);

    // Nothing was owed after all.
    DB::beginTransaction();
    ($this->make)();
    expect($heard)->toHaveCount(1);
    DB::rollBack();
    expect($heard)->toHaveCount(1);
});

it('writes what happened to a due into the activity log, without its notes', function () {
    $id = ($this->make)(['notes' => 'He lost his job']);
    ($this->client)()->patchJson("/api/v1/dues/{$id}", ['notes' => 'He found one', 'amount' => ['amount' => 60000, 'currency' => 'EGP']])->assertOk();
    ($this->client)()->patchJson("/api/v1/dues/{$id}", ['title' => 'Dinner'])->assertOk();
    ($this->client)()->patchJson("/api/v1/dues/{$id}", ['is_cancelled' => true])->assertOk();
    ($this->client)()->deleteJson("/api/v1/dues/{$id}")->assertNoContent();

    $log = Tenants::within($this->workspace, fn () => ActivityLog::query()->where('subject_id', $id)->orderBy('id')->get());
    expect($log->pluck('action')->all())->toBe(['due.created', 'due.updated', 'due.updated', 'due.deleted'])
        ->and($log->pluck('subject_type')->unique()->all())->toBe(['due'])
        ->and($log[1]->changes)->toEqual(['amount' => ['old' => 50000, 'new' => 60000], 'also_changed' => ['notes']])
        ->and($log[2]->changes)->toEqual(['status' => ['old' => 'open', 'new' => 'cancelled']])
        ->and(json_encode($log->pluck('changes')))->not->toContain('job')->not->toContain('found');
});

it('takes its files with it when it is deleted, and keeps them when it may not be', function () {
    Storage::fake('local');
    $id = ($this->make)();
    ($this->client)()->post('/api/v1/attachments', [
        'file' => UploadedFile::fake()->createWithContent('note.pdf', "%PDF-1.4\nsigned"), 'attachable_type' => 'due', 'attachable_id' => $id, 'kind' => 'contract',
    ], ['Accept' => 'application/json'])->assertCreated();
    $files = fn (): int => count(Storage::disk('local')->allFiles());
    $rows = fn (): int => Tenants::within($this->workspace, fn () => Attachment::query()->count());

    ($this->settle)($id, 100);
    ($this->client)()->deleteJson("/api/v1/dues/{$id}")->assertApiError(409, 'due_has_payments');
    expect([$rows(), $files()])->toBe([1, 1]);

    ($this->settle)($id, -100);
    ($this->client)()->deleteJson("/api/v1/dues/{$id}")->assertNoContent();
    expect([$rows(), $files()])->toBe([0, 0]);
});

it('carries attachments', function () {
    Storage::fake('local');
    $id = ($this->make)();
    ($this->client)()->post('/api/v1/attachments', [
        'file' => UploadedFile::fake()->createWithContent('note.pdf', "%PDF-1.4\nsigned"), 'attachable_type' => 'due', 'attachable_id' => $id, 'kind' => 'contract',
    ], ['Accept' => 'application/json'])->assertCreated()->assertContract();

    ($this->client)()->getJson("/api/v1/dues/{$id}")->assertOk()->assertContract()->assertJsonPath('data.attachments.0.original_name', 'note.pdf');
    ($this->client)()->getJson('/api/v1/dues')->assertOk()->assertContract()->assertJsonPath('data.0.attachments.0.original_name', 'note.pdf');
    expect(Tenants::within($this->workspace, fn () => Attachment::query()->sole()->attachable_type))->toBe('due');
});
