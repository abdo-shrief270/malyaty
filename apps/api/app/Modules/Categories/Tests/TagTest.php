<?php

use App\Modules\Categories\Actions\SaveTag;
use App\Modules\Categories\Models\Tag;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Pagination\Cursor;

beforeEach(function () {
    $this->workspace = Tenants::workspace();
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
    $this->make = fn (string $name, $user = null): string => ($this->client)($user)->postJson('/api/v1/tags', ['name' => $name])->assertCreated()->json('data.id');
});

it('creates, shows, renames and deletes a tag', function () {
    $created = ($this->client)()->postJson('/api/v1/tags', ['name' => "  Summer \u{00A0} trip \u{200F}"])->assertCreated()->assertContract()
        ->assertJsonPath('data.name', 'Summer trip')->assertJsonPath('data.can', ['update' => true, 'delete' => true]);
    $id = $created->json('data.id');

    ($this->client)()->getJson("/api/v1/tags/{$id}")->assertOk()->assertContract()->assertJsonPath('data', $created->json('data'));
    // Its own name in another case is free.
    ($this->client)()->patchJson("/api/v1/tags/{$id}", ['name' => 'SUMMER trip'])->assertOk()->assertContract()->assertJsonPath('data.name', 'SUMMER trip');
    ($this->client)()->patchJson("/api/v1/tags/{$id}", ['name' => 'SUMMER trip'])->assertOk();
    ($this->client)()->deleteJson("/api/v1/tags/{$id}")->assertNoContent()->assertContract();
    ($this->client)()->getJson("/api/v1/tags/{$id}")->assertApiError(404, 'not_found')->assertContract();

    $log = Tenants::within($this->workspace, fn () => ActivityLog::query()->where('subject_id', $id)->orderBy('id')->get());
    expect($log->pluck('action')->all())->toBe(['tag.created', 'tag.updated', 'tag.deleted'])
        ->and($log[1]->changes)->toEqual(['name' => ['old' => 'Summer trip', 'new' => 'SUMMER trip']]);
});

it('uses a name once in a workspace, whatever its case and spaces', function (string $first, string $second) {
    ($this->make)($first);
    $other = ($this->make)('something else');

    ($this->client)()->postJson('/api/v1/tags', ['name' => $second])->assertValidationFailed(['name'])->assertContract();
    ($this->client)()->patchJson("/api/v1/tags/{$other}", ['name' => $second])->assertValidationFailed(['name'])->assertContract();
    // Another workspace has its own.
    $elsewhere = Tenants::workspace();
    Tenants::as($this, $elsewhere->owner, $elsewhere)->postJson('/api/v1/tags', ['name' => $second])->assertCreated();

    expect(Tenants::within($this->workspace, fn () => Tag::query()->count()))->toBe(2);
})->with([
    'case' => ['Travel', 'tRAVEL'],
    'case outside ASCII' => ['Été', 'ÉTÉ'],
    'spaces' => ['North coast', "  north \u{00A0} coast "],
    'Arabic with a direction mark' => ['سفر', "سفر\u{200F}"],
    'the same letters composed differently' => ["Caf\u{00E9}", "Cafe\u{0301}"],
]);

it('lets the database decide between two at once', function () {
    ($this->make)('Travel');

    // The check of the first request has passed when the second one writes: only the index is left to say no.
    expect(fn () => Tenants::within($this->workspace, fn () => app(SaveTag::class)->handle(null, 'travel')))
        ->toThrow(ApiException::class)
        ->and(Tenants::within($this->workspace, fn () => Tag::query()->count()))->toBe(1);
});

it('refuses a bad name', function (mixed $name) {
    ($this->client)()->postJson('/api/v1/tags', ['name' => $name])->assertValidationFailed(['name'])->assertContract();
})->with([[''], [null], [" \u{200F}"], [['a']], [str_repeat('x', 51)], ["a\0b"]]);

it('lists the tags by name, page by page', function () {
    foreach (['banana', 'Apple', 'cherry', 'سفر', 'Banana split'] as $name) {
        ($this->make)($name);
    }

    $names = [];
    $cursor = '';
    do {
        $page = ($this->client)()->getJson('/api/v1/tags?limit=2&cursor='.$cursor)->assertOk()->assertContract();
        array_push($names, ...$page->json('data.*.name'));
        $cursor = $page->json('meta.next_cursor');
    } while ($cursor !== null);

    expect($names)->toBe(['Apple', 'banana', 'Banana split', 'cherry', 'سفر']);
});

it('finds tags by a part of the name', function () {
    foreach (['Banana', 'Banana split', '100%', 'a_b'] as $name) {
        ($this->make)($name);
    }
    $find = fn (string $text) => ($this->client)()->getJson('/api/v1/tags?filter[name]='.urlencode($text))->assertOk()->assertContract()->json('data.*.name');

    expect($find('NANA'))->toBe(['Banana', 'Banana split'])
        ->and($find('%'))->toBe(['100%'])
        ->and($find('_'))->toBe(['a_b'])
        ->and($find('\\'))->toBe([]);
});

it('answers a forged cursor or filter with a validation error', function (string $query, string $field) {
    ($this->make)('Travel');

    ($this->client)()->getJson('/api/v1/tags?'.$query)->assertValidationFailed([$field])->assertContract();
})->with([
    'no cursor at all' => ['cursor=nonsense', 'cursor'],
    'a cursor of another list' => ['cursor='.(new Cursor(['id' => 'x']))->encode(), 'cursor'],
    'too many' => ['limit=101', 'limit'],
    'a list for a name' => ['filter[name][]=x', 'filter.name'],
    'a long name' => ['filter[name]='.str_repeat('x', 51), 'filter.name'],
]);

it('neither reads nor changes a tag of another workspace', function () {
    $other = Tenants::workspace();
    $theirs = Tenants::within($other, fn () => app(SaveTag::class)->handle(null, 'Theirs'), as: $other->owner);

    expect(($this->client)()->getJson('/api/v1/tags')->json('data'))->toBe([]);
    ($this->client)()->getJson("/api/v1/tags/{$theirs->id}")->assertApiError(404, 'not_found')->assertContract();
    ($this->client)()->patchJson("/api/v1/tags/{$theirs->id}", ['name' => 'Taken'])->assertApiError(404, 'not_found')->assertContract();
    ($this->client)()->deleteJson("/api/v1/tags/{$theirs->id}")->assertApiError(404, 'not_found')->assertContract();

    expect(Tenants::within($other, fn () => $theirs->refresh())->name)->toBe('Theirs');
});

it('lets a viewer read, a member change their own, and an admin change all', function () {
    $viewer = Tenants::member($this->workspace, Role::VIEWER);
    $member = Tenants::member($this->workspace);
    $admin = Tenants::member($this->workspace, Role::ADMIN);
    $shared = ($this->make)('Shared');
    $own = ($this->make)('Own', $member);

    ($this->client)($viewer)->getJson("/api/v1/tags/{$shared}")->assertOk()->assertJsonPath('data.can', ['update' => false, 'delete' => false]);
    ($this->client)($viewer)->postJson('/api/v1/tags', ['name' => 'X'])->assertApiError(403, 'forbidden')->assertContract();
    ($this->client)($viewer)->patchJson("/api/v1/tags/{$shared}", ['name' => 'X'])->assertApiError(403, 'forbidden')->assertContract();
    ($this->client)($viewer)->deleteJson("/api/v1/tags/{$shared}")->assertApiError(403, 'forbidden')->assertContract();

    ($this->client)($member)->patchJson("/api/v1/tags/{$shared}", ['name' => 'X'])->assertApiError(403, 'forbidden');
    ($this->client)($member)->deleteJson("/api/v1/tags/{$shared}")->assertApiError(403, 'forbidden');
    ($this->client)($member)->patchJson("/api/v1/tags/{$own}", ['name' => 'Still own'])->assertOk();

    ($this->client)($admin)->deleteJson("/api/v1/tags/{$own}")->assertNoContent();
    $outsider = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Nothing', []));
    ($this->client)($outsider)->getJson('/api/v1/tags')->assertApiError(403, 'forbidden')->assertContract();
});
