<?php

use App\Modules\Contacts\Actions\SaveContact;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    $this->workspace = Tenants::workspace();
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
    $this->make = fn (array $data, $user = null): string => ($this->client)($user)->postJson('/api/v1/contacts', ['is_person' => true, ...$data])->assertCreated()->assertContract()->json('data.id');
});

it('creates, shows, changes, archives and deletes a contact', function () {
    $created = ($this->client)()->postJson('/api/v1/contacts', [
        'name' => "  Ahmed \u{00A0} Ali ", 'phone' => "\u{202A}+٢٠ ١٠٠ (123)–4567\u{202C}", 'email' => 'Ahmed.Ali@Example.com', 'notes' => "Line one\nline two", 'is_client' => true, 'is_person' => true,
    ])->assertCreated()->assertContract();
    $id = $created->json('data.id');

    expect($created->json('data'))->toMatchArray([
        'name' => 'Ahmed Ali', 'phone' => '+20 100 (123)-4567', 'email' => 'Ahmed.Ali@Example.com', 'notes' => "Line one\nline two",
        'is_client' => true, 'is_vendor' => false, 'is_employee' => false, 'is_person' => true, 'linked_user_id' => null, 'is_archived' => false,
        'balance' => ['receivable' => [], 'payable' => []], 'can' => ['update' => true, 'delete' => true],
    ]);
    ($this->client)()->getJson("/api/v1/contacts/{$id}")->assertOk()->assertContract()->assertJsonPath('data', $created->json('data'));

    ($this->client)()->patchJson("/api/v1/contacts/{$id}", ['is_client' => false, 'is_vendor' => true, 'phone' => null, 'is_archived' => true])->assertOk()->assertContract()
        ->assertJsonPath('data.is_client', false)->assertJsonPath('data.is_vendor', true)->assertJsonPath('data.phone', null)->assertJsonPath('data.is_archived', true)
        ->assertJsonPath('data.email', 'Ahmed.Ali@Example.com');
    ($this->client)()->patchJson("/api/v1/contacts/{$id}", ['is_archived' => false])->assertOk()->assertJsonPath('data.is_archived', false);

    ($this->client)()->deleteJson("/api/v1/contacts/{$id}")->assertNoContent()->assertContract();
    ($this->client)()->getJson("/api/v1/contacts/{$id}")->assertApiError(404, 'not_found')->assertContract();
    ($this->client)()->patchJson("/api/v1/contacts/{$id}", ['name' => 'X'])->assertApiError(404, 'not_found');
    ($this->client)()->deleteJson("/api/v1/contacts/{$id}")->assertApiError(404, 'not_found');
    expect(($this->client)()->getJson('/api/v1/contacts')->json('data'))->toBe([]);
});

it('refuses bad input and stores nothing', function (array $data, string $field) {
    ($this->client)()->postJson('/api/v1/contacts', ['name' => 'Ahmed', 'is_person' => true, ...$data])->assertValidationFailed([$field])->assertContract();

    expect(Tenants::within($this->workspace, fn () => Contact::query()->count()))->toBe(0);
})->with([
    'no name' => [['name' => ''], 'name'],
    'a name of marks' => [['name' => "\u{200F}\u{0640}"], 'name'],
    'a control character' => [['name' => "a\0b"], 'name'],
    'a long name' => [['name' => str_repeat('x', 151)], 'name'],
    'no role' => [['is_person' => false], 'is_client'],
    'a role that is no answer' => [['is_vendor' => 'maybe'], 'is_vendor'],
    'letters for a phone' => [['phone' => 'call me'], 'phone'],
    'two digits' => [['phone' => '+ 12'], 'phone'],
    'a long phone' => [['phone' => str_repeat('1', 41)], 'phone'],
    'a list for a phone' => [['phone' => ['1234']], 'phone'],
    'no email' => [['email' => 'ahmed'], 'email'],
    'a null byte in the notes' => [['notes' => "a\0b"], 'notes'],
    'long notes' => [['notes' => str_repeat('x', 2001)], 'notes'],
    'a linked user that is no id' => [['linked_user_id' => 'x'], 'linked_user_id'],
]);

it('takes phone numbers as people write them', function (string $typed, string $kept) {
    expect(($this->client)()->postJson('/api/v1/contacts', ['name' => 'A', 'is_person' => true, 'phone' => $typed])->assertCreated()->json('data.phone'))->toBe($kept);
})->with([['122', '122'], ['(02) 2735-1234 x12', '(02) 2735-1234 x12'], ['٠١٠٠١٢٣٤٥٦٧', '01001234567'], ['۰۲۱ ۸۸', '021 88']]);

it('keeps the longest notes and names', function () {
    $id = ($this->make)(['name' => str_repeat('ﷺ', 150), 'notes' => str_repeat("سطر\n", 499).'س']);

    ($this->client)()->getJson("/api/v1/contacts/{$id}")->assertOk()->assertJsonPath('data.name', str_repeat('ﷺ', 150));
});

it('keeps at least one role through every change', function () {
    $id = ($this->make)(['name' => 'Ahmed']);

    ($this->client)()->patchJson("/api/v1/contacts/{$id}", ['is_person' => false])->assertValidationFailed(['is_client'])->assertContract();
    ($this->client)()->patchJson("/api/v1/contacts/{$id}", ['is_person' => false, 'is_employee' => true])->assertOk();
    ($this->client)()->patchJson("/api/v1/contacts/{$id}", ['name' => null])->assertValidationFailed(['name']);
});

it('allows two contacts of the same name', function () {
    ($this->make)(['name' => 'Mohamed Ahmed']);
    ($this->make)(['name' => 'Mohamed Ahmed']);

    expect(($this->client)()->getJson('/api/v1/contacts')->json('data.*.name'))->toBe(['Mohamed Ahmed', 'Mohamed Ahmed']);
});

it('links an active member of this workspace once', function () {
    $member = Tenants::member($this->workspace);
    $suspended = Tenants::member($this->workspace);
    Tenants::within($this->workspace, fn () => WorkspaceMember::query()->where('user_id', $suspended->id)->update(['status' => WorkspaceMember::SUSPENDED]));
    $stranger = Tenants::workspace()->owner;
    $refused = fn (string $id): array => ($this->client)()->postJson('/api/v1/contacts', ['name' => 'X', 'is_person' => true, 'linked_user_id' => $id])->assertValidationFailed(['linked_user_id'])->assertContract()->json();

    // Nobody learns which users exist.
    expect($refused($stranger->id))->toBe($refused('01jzzzzzzzzzzzzzzzzzzzzzzz'))->toBe($refused($suspended->id));

    $id = ($this->make)(['name' => 'Sara', 'linked_user_id' => strtoupper($member->id)]);
    ($this->client)()->getJson("/api/v1/contacts/{$id}")->assertJsonPath('data.linked_user_id', $member->id);
    $refused($member->id);
    $second = ($this->make)(['name' => 'Second']);
    ($this->client)()->patchJson("/api/v1/contacts/{$second}", ['linked_user_id' => $member->id])->assertValidationFailed(['linked_user_id'])->assertContract();

    // The member left: the contact stays as it is and can still be changed.
    Tenants::within($this->workspace, fn () => WorkspaceMember::query()->where('user_id', $member->id)->delete());
    ($this->client)()->patchJson("/api/v1/contacts/{$id}", ['name' => 'Sara A.', 'linked_user_id' => $member->id])->assertOk()->assertJsonPath('data.linked_user_id', $member->id);
    // A deleted contact frees the link, and another workspace has its own.
    Tenants::member($this->workspace, user: $member);
    ($this->client)()->deleteJson("/api/v1/contacts/{$id}")->assertNoContent();
    ($this->client)()->patchJson("/api/v1/contacts/{$second}", ['linked_user_id' => $member->id])->assertOk();
});

it('finds contacts by name, phone and email', function (string $text, array $names) {
    ($this->make)(['name' => 'أحمد علي', 'phone' => '(0100) 123-4567']);
    ($this->make)(['name' => 'فاطمة', 'email' => 'Fatma.H@example.com']);
    ($this->make)(['name' => '100% Cotton_Co', 'phone' => '02 555']);

    expect(($this->client)()->getJson('/api/v1/contacts?filter[search]='.urlencode($text))->assertOk()->assertContract()->json('data.*.name'))->toBe($names);
})->with([
    'without the hamza' => ['احمد', ['أحمد علي']],
    'with tashkeel' => ['أَحْمَد', ['أحمد علي']],
    'ة as ه' => ['فاطمه', ['فاطمة']],
    'a part of the email in another case' => ['fatma.h@EX', ['فاطمة']],
    'a phone with other spaces' => ['0100 1234', ['أحمد علي']],
    'a phone in Arabic digits' => ['٠١٠٠١٢٣', ['أحمد علي']],
    'digits of a name and of a phone' => ['100', ['100% Cotton_Co', 'أحمد علي']],
    'a wildcard as a character' => ['100%', ['100% Cotton_Co']],
    'the other wildcard' => ['n_c', ['100% Cotton_Co']],
    'a backslash' => ['\\', []],
    'nothing alike' => ['زياد', []],
]);

it('filters by role and archive', function () {
    ($this->make)(['name' => 'Both', 'is_client' => true, 'is_vendor' => true]);
    ($this->make)(['name' => 'Staff', 'is_employee' => true, 'is_person' => false]);
    $old = ($this->make)(['name' => 'Old']);
    ($this->client)()->patchJson("/api/v1/contacts/{$old}", ['is_archived' => true])->assertOk();
    $names = fn (string $query) => ($this->client)()->getJson('/api/v1/contacts?'.$query)->assertOk()->assertContract()->json('data.*.name');

    expect($names('filter[role]=vendor'))->toBe(['Both'])
        ->and($names('filter[role]=person'))->toBe(['Both', 'Old'])
        ->and($names('filter[role]=employee'))->toBe(['Staff'])
        ->and($names('filter[is_archived]=true'))->toBe(['Old'])
        ->and($names('filter[is_archived]=false&filter[role]=person'))->toBe(['Both'])
        ->and($names(''))->toBe(['Both', 'Old', 'Staff']);
});

it('lists by name, page by page, also when names are the same', function () {
    foreach (['باسم', 'أحمد', 'احمد', 'أحمد', 'Zed'] as $name) {
        ($this->make)(['name' => $name]);
    }

    $ids = $names = [];
    $cursor = '';
    do {
        $page = ($this->client)()->getJson('/api/v1/contacts?limit=2&cursor='.$cursor)->assertOk()->assertContract();
        array_push($names, ...$page->json('data.*.name'));
        array_push($ids, ...$page->json('data.*.id'));
        $cursor = $page->json('meta.next_cursor');
    } while ($cursor !== null);

    expect($names)->toHaveCount(5)->and(array_unique($ids))->toHaveCount(5)->and(array_slice($names, 0, 1))->toBe(['Zed'])->and($names[4])->toBe('باسم');
});

it('answers a forged cursor or filter with a validation error', function (string $query, string $field) {
    ($this->make)(['name' => 'Ahmed']);

    ($this->client)()->getJson('/api/v1/contacts?'.$query)->assertValidationFailed([$field])->assertContract();
})->with([
    'no cursor at all' => ['cursor=nonsense', 'cursor'],
    'a cursor of another list' => ['cursor='.(new Cursor(['id' => 'x']))->encode(), 'cursor'],
    'too many' => ['limit=101', 'limit'],
    'an unknown role' => ['filter[role]=boss', 'filter.role'],
    'a list for a role' => ['filter[role][]=client', 'filter.role'],
    'a list for the text' => ['filter[search][]=x', 'filter.search'],
    'a long text' => ['filter[search]='.str_repeat('x', 101), 'filter.search'],
    'an unknown archive' => ['filter[is_archived]=perhaps', 'filter.is_archived'],
    'no filter at all' => ['filter=x', 'filter'],
]);

it('neither reads nor changes a contact of another workspace', function () {
    $other = Tenants::workspace();
    $theirs = contactOf($other, 'Theirs');

    expect(($this->client)()->getJson('/api/v1/contacts')->json('data'))->toBe([]);
    ($this->client)()->getJson("/api/v1/contacts/{$theirs->id}")->assertApiError(404, 'not_found')->assertContract();
    ($this->client)()->getJson("/api/v1/contacts/{$theirs->id}/balance")->assertApiError(404, 'not_found')->assertContract();
    ($this->client)()->patchJson("/api/v1/contacts/{$theirs->id}", ['name' => 'Taken'])->assertApiError(404, 'not_found')->assertContract();
    ($this->client)()->deleteJson("/api/v1/contacts/{$theirs->id}")->assertApiError(404, 'not_found')->assertContract();

    expect(Tenants::within($other, fn () => $theirs->refresh())->name)->toBe('Theirs');
});

it('lets a viewer read, a member change their own, and an admin change all', function () {
    $viewer = Tenants::member($this->workspace, Role::VIEWER);
    $member = Tenants::member($this->workspace);
    $admin = Tenants::member($this->workspace, Role::ADMIN);
    $shared = ($this->make)(['name' => 'Shared']);
    $own = ($this->make)(['name' => 'Own'], $member);

    ($this->client)($viewer)->getJson("/api/v1/contacts/{$shared}")->assertOk()->assertJsonPath('data.can', ['update' => false, 'delete' => false]);
    ($this->client)($viewer)->postJson('/api/v1/contacts', ['name' => 'X', 'is_person' => true])->assertApiError(403, 'forbidden')->assertContract();
    ($this->client)($viewer)->patchJson("/api/v1/contacts/{$shared}", ['name' => 'X'])->assertApiError(403, 'forbidden')->assertContract();
    ($this->client)($viewer)->deleteJson("/api/v1/contacts/{$shared}")->assertApiError(403, 'forbidden')->assertContract();

    ($this->client)($member)->getJson("/api/v1/contacts/{$shared}")->assertOk()->assertJsonPath('data.can', ['update' => false, 'delete' => false]);
    ($this->client)($member)->patchJson("/api/v1/contacts/{$shared}", ['name' => 'X'])->assertApiError(403, 'forbidden');
    ($this->client)($member)->deleteJson("/api/v1/contacts/{$shared}")->assertApiError(403, 'forbidden');
    ($this->client)($member)->patchJson("/api/v1/contacts/{$own}", ['name' => 'Still own'])->assertOk();

    ($this->client)($admin)->deleteJson("/api/v1/contacts/{$own}")->assertNoContent();
    $outsider = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Nothing', []));
    foreach (['contacts', "contacts/{$shared}", "contacts/{$shared}/balance"] as $path) {
        ($this->client)($outsider)->getJson('/api/v1/'.$path)->assertApiError(403, 'forbidden')->assertContract();
    }
});

it('writes the name of a contact into the activity log and nothing else about them', function () {
    $member = Tenants::member($this->workspace);
    $id = ($this->make)(['name' => 'Ahmed', 'phone' => '01001234567', 'email' => 'ahmed@example.com', 'notes' => 'Owes a favour']);
    ($this->client)()->patchJson("/api/v1/contacts/{$id}", ['name' => 'Ahmed Ali', 'phone' => '01117654321', 'email' => 'new@example.com', 'notes' => 'Paid it back', 'linked_user_id' => $member->id, 'is_client' => true])->assertOk();
    // Nothing changed, nothing to say.
    ($this->client)()->patchJson("/api/v1/contacts/{$id}", ['name' => 'Ahmed Ali'])->assertOk();
    ($this->client)()->deleteJson("/api/v1/contacts/{$id}")->assertNoContent();

    $log = Tenants::within($this->workspace, fn () => ActivityLog::query()->where('subject_id', $id)->orderBy('id')->get());
    expect($log->pluck('action')->all())->toBe(['contact.created', 'contact.updated', 'contact.deleted'])
        ->and($log->pluck('subject_type')->unique()->all())->toBe(['contact'])
        ->and($log[0]->changes)->toEqual(['name' => 'Ahmed', 'is_person' => true])
        ->and($log[1]->changes)->toEqual([
            'name' => ['old' => 'Ahmed', 'new' => 'Ahmed Ali'], 'is_client' => ['old' => false, 'new' => true],
            'also_changed' => ['phone', 'email', 'notes', 'linked_user_id'],
        ])
        ->and($log[2]->changes)->toEqual(['name' => 'Ahmed Ali']);
});

it('keeps contacts out of the errors of failed queries', function () {
    $contact = contactOf($this->workspace);
    DB::statement('alter table contacts add constraint contacts_test_check check (name not like \'%Secret%\')');
    $save = fn () => Tenants::within($this->workspace, fn () => DB::transaction(fn () => app(SaveContact::class)->handle($contact, ['name' => 'Secret Person', 'phone' => '01001234567', 'email' => 'secret@example.com'])), as: $this->workspace->owner);

    expect($save)->toThrow(function (Throwable $e) {
        expect($e)->toBeInstanceOf(RuntimeException::class)->not->toBeInstanceOf(PDOException::class)
            ->and($e->getPrevious())->toBeNull()
            ->and($e->getMessage())->toContain('23514')->not->toContain('Secret')->not->toContain('0100')->not->toContain('example.com');
    });
});

it('refuses a contact without a role from other modules too', function () {
    expect(fn () => Tenants::within($this->workspace, fn () => app(SaveContact::class)->handle(null, ['name' => 'Imported'])))
        ->toThrow(fn (ApiException $e) => expect($e->status)->toBe(422)->and($e->details['fields'])->toHaveKey('is_client'));
    expect(Tenants::within($this->workspace, fn () => Contact::query()->count()))->toBe(0);
});

it('puts contacts into the navigation of everybody who may see them', function () {
    $nav = fn ($user) => collect(($this->client)($user)->getJson('/api/v1/me/capabilities')->assertOk()->json('nav'))->firstWhere('key', 'contacts');

    expect($nav($this->workspace->owner))->toBe(['key' => 'contacts', 'route' => '/app/contacts', 'icon' => 'users'])
        ->and($nav(Tenants::member($this->workspace, Tenants::role($this->workspace, 'Nothing', []))))->toBeNull();

    // A role may have the dues without the contacts, and needs a way in.
    $keeper = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Dues only', ['dues.view']));
    expect(collect(($this->client)($keeper)->getJson('/api/v1/me/capabilities')->json('nav'))->pluck('key')->all())->toContain('dues')->not->toContain('contacts');
});
