<?php

use App\Modules\Categories\Models\Category;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->workspace = Tenants::workspace();
    $this->reorder = fn (mixed $ids) => Tenants::as($this, $this->workspace->owner, $this->workspace)->postJson('/api/v1/categories/reorder', ['ids' => $ids]);
    $this->group = fn (?string $parentKey, string $kind = 'expense'): array => Tenants::within($this->workspace, fn () => Category::query()
        ->inGroup($parentKey === null ? null : Category::query()->where('default_key', $parentKey)->sole()->id, $kind)->orderBy('sort')->pluck('id')->all());
});

it('puts the children of one parent in a new order', function () {
    $new = array_reverse(($this->group)('food'));

    $response = ($this->reorder)($new)->assertOk()->assertContract();

    expect($response->json('data.*.id'))->toBe($new)->and($response->json('data.*.sort'))->toBe([1, 2, 3])
        ->and(($this->group)('food'))->toBe($new);
    $listed = Tenants::as($this, $this->workspace->owner, $this->workspace)->getJson('/api/v1/categories')->collect('data')->pluck('id')->all();
    expect(array_values(array_intersect($listed, $new)))->toBe($new);

    // The same order again is no news.
    ($this->reorder)($new)->assertOk();
    expect(Tenants::within($this->workspace, fn () => ActivityLog::query()->where('action', 'category.reordered')->sole())->changes['ids']['new'])->toBe($new);
});

it('puts the parents of one kind in a new order and leaves the other kind alone', function () {
    $income = ($this->group)(null, 'income');
    $new = array_reverse(($this->group)(null));

    ($this->reorder)($new)->assertOk()->assertContract();

    expect(($this->group)(null))->toBe($new)->and(($this->group)(null, 'income'))->toBe($income);
});

it('refuses a list that is not exactly one group', function (Closure $list) {
    $before = ($this->group)('food');

    ($this->reorder)($list($this, $before))->assertValidationFailed(['ids'])->assertContract();

    expect(($this->group)('food'))->toBe($before);
})->with([
    'nothing' => [fn () => []],
    'no list' => [fn () => 'all'],
    'an object' => [fn ($test, $ids) => ['first' => $ids[0]]],
    'one missing' => [fn ($test, $ids) => array_slice(array_reverse($ids), 1)],
    'one twice' => [fn ($test, $ids) => [$ids[1], $ids[0], $ids[0]]],
    'one twice on top of all' => [fn ($test, $ids) => [...$ids, $ids[0]]],
    'one of another parent' => [fn ($test, $ids) => [...$ids, ($test->group)('housing')[0]]],
    'one of another parent instead' => [fn ($test, $ids) => [$ids[1], $ids[0], ($test->group)('housing')[0]]],
    'parents of both kinds' => [fn ($test) => [...($test->group)(null), ...($test->group)(null, 'income')]],
    'one that does not exist' => [fn ($test, $ids) => [...$ids, '01jabcdefghjkmnpqrstvwxyz0']],
    'something that is no id' => [fn ($test, $ids) => [$ids[0], ['x'], null]],
    'a first one that is no id' => [fn ($test, $ids) => ["\0", $ids[0], $ids[1]]],
]);

it('counts archived categories as part of the group', function () {
    $ids = ($this->group)('food');
    Tenants::as($this, $this->workspace->owner, $this->workspace)->patchJson("/api/v1/categories/{$ids[0]}", ['is_archived' => true])->assertOk();

    ($this->reorder)([$ids[2], $ids[1]])->assertValidationFailed(['ids']);
    ($this->reorder)([$ids[2], $ids[1], $ids[0]])->assertOk();
});

it('takes the lock of the workspace before it reads the group', function () {
    $ids = ($this->group)('food');
    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = $query->sql;
    });

    ($this->reorder)(array_reverse($ids))->assertOk();

    $lock = array_find_key($queries, fn (string $sql) => str_contains($sql, 'pg_advisory_xact_lock'));
    $read = array_find_key($queries, fn (string $sql) => str_contains($sql, 'from "categories"'));
    expect($lock)->toBeInt()->and($read)->toBeGreaterThan($lock);
});
