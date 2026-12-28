<?php

use App\Modules\Categories\Actions\CreateCategory;
use App\Modules\Categories\Models\Category;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->workspace = Tenants::workspace();
    $this->owner = $this->workspace->owner;
    $this->client = fn ($user = null, $workspace = null) => Tenants::as($this, $user ?? $this->owner, $workspace ?? $this->workspace);
    // A category made through the API by the given member.
    $this->make = fn (array $data, $user = null) => ($this->client)($user)->postJson('/api/v1/categories', ['name' => 'Pets', ...$data])->assertCreated()->json('data');
    $this->row = fn (string $id): ?Category => Tenants::within($this->workspace, fn () => Category::query()->find($id));
    $this->default = fn (string $key): Category => Tenants::within($this->workspace, fn () => Category::query()->where('default_key', $key)->sole());
});

it('lists the whole tree, each parent followed by its children', function () {
    $response = ($this->client)()->getJson('/api/v1/categories')->assertOk()->assertContract();
    $rows = $response->collect('data');

    expect($rows->pluck('kind')->unique()->values()->all())->toBe(['expense', 'income'])
        ->and($rows->count())->toBeGreaterThan(50);

    $parent = null;
    $lastSort = [];
    foreach ($rows as $row) {
        if ($row['parent_id'] === null) {
            $parent = $row;
        } else {
            expect($row['parent_id'])->toBe($parent['id'])->and($row['kind'])->toBe($parent['kind']);
        }
        $group = $row['parent_id'] ?? $row['kind'];
        expect($row['sort'])->toBeGreaterThan($lastSort[$group] ?? 0);
        $lastSort[$group] = $row['sort'];
    }
});

it('filters the list by kind and by archive', function () {
    $food = ($this->default)('food');
    ($this->client)()->patchJson("/api/v1/categories/{$food->id}", ['is_archived' => true])->assertOk();
    $list = fn (string $query) => ($this->client)()->getJson('/api/v1/categories?'.$query)->assertOk()->assertContract()->collect('data');

    expect($list('filter[kind]=income')->pluck('kind')->unique()->all())->toBe(['income'])
        ->and($list('filter[is_archived]=true'))->toHaveCount(4)
        ->and($list('filter[is_archived]=1&filter[kind]=income'))->toHaveCount(0)
        ->and($list('filter[is_archived]=false')->pluck('id'))->not->toContain($food->id)
        ->and($list('filter[kind]=')->count())->toBe($list('')->count());
});

it('refuses a filter that does not exist', function (string $query, string $field) {
    ($this->client)()->getJson('/api/v1/categories?'.$query)->assertValidationFailed([$field])->assertContract();
})->with([
    ['filter[kind]=transfer', 'filter.kind'],
    ['filter[kind][]=income', 'filter.kind'],
    ['filter[is_archived]=maybe', 'filter.is_archived'],
    ['filter=income', 'filter'],
    ['filter[kind]=%FF', 'filter.kind'],
]);

it('creates, shows, changes and deletes a category', function () {
    $created = ($this->client)()->postJson('/api/v1/categories', [
        'name' => 'حيوانات أليفة', 'kind' => 'expense', 'icon' => 'heart-handshake', 'color' => '#ab12cd', 'budget_group' => 'wants',
    ])->assertCreated()->assertContract()
        ->assertJsonPath('data.name', 'حيوانات أليفة')
        ->assertJsonPath('data.parent_id', null)
        ->assertJsonPath('data.color', '#AB12CD')
        ->assertJsonPath('data.budget_group', 'wants')
        ->assertJsonPath('data.system_key', null)
        ->assertJsonPath('data.is_archived', false)
        ->assertJsonPath('data.can', ['update' => true, 'archive' => true, 'delete' => true]);
    $id = $created->json('data.id');

    ($this->client)()->getJson("/api/v1/categories/{$id}")->assertOk()->assertContract()->assertJsonPath('data', $created->json('data'));
    ($this->client)()->patchJson("/api/v1/categories/{$id}", ['name' => 'Cats', 'icon' => null, 'color' => null])
        ->assertOk()->assertContract()->assertJsonPath('data.name', 'Cats')->assertJsonPath('data.icon', null)->assertJsonPath('data.budget_group', 'wants');
    // The same again changes nothing and logs nothing.
    ($this->client)()->patchJson("/api/v1/categories/{$id}", ['name' => 'Cats', 'kind' => 'expense', 'parent_id' => null, 'is_archived' => false])->assertOk();
    ($this->client)()->deleteJson("/api/v1/categories/{$id}")->assertNoContent()->assertContract();
    ($this->client)()->getJson("/api/v1/categories/{$id}")->assertApiError(404, 'not_found')->assertContract();

    $log = Tenants::within($this->workspace, fn () => ActivityLog::query()->where('subject_id', $id)->orderBy('id')->get());
    expect($log->pluck('action')->all())->toBe(['category.created', 'category.updated', 'category.deleted'])
        ->and($log[0]->user_id)->toBe($this->owner->id)
        ->and($log[1]->changes['name'])->toEqual(['old' => 'حيوانات أليفة', 'new' => 'Cats']);
});

it('puts a new category at the end of its group and gives a child what its parent has', function () {
    $parent = ($this->make)(['kind' => 'expense', 'budget_group' => 'savings']);
    $first = ($this->make)(['parent_id' => $parent['id'], 'name' => 'Food for the cat']);
    $second = ($this->make)(['parent_id' => $parent['id'], 'kind' => 'expense', 'budget_group' => 'needs']);
    $third = ($this->make)(['parent_id' => $parent['id'], 'budget_group' => null]);

    expect($first)->toMatchArray(['parent_id' => $parent['id'], 'kind' => 'expense', 'budget_group' => 'savings', 'sort' => 1])
        ->and($second)->toMatchArray(['budget_group' => 'needs', 'sort' => 2])
        ->and($third)->toMatchArray(['budget_group' => null, 'sort' => 3]);

    $parents = ($this->client)()->getJson('/api/v1/categories?filter[kind]=expense')->collect('data')->whereNull('parent_id');
    expect($parents->last()['id'])->toBe($parent['id']);
});

it('refuses a category that cannot be', function (array $change, string $field) {
    ($this->client)()->postJson('/api/v1/categories', ['name' => 'Pets', 'kind' => 'expense', ...$change])->assertValidationFailed([$field])->assertContract();
})->with([
    'no name' => [['name' => ''], 'name'],
    'only invisible marks for a name' => [['name' => "\u{200F} \u{200E}"], 'name'],
    'a list for a name' => [['name' => ['a']], 'name'],
    'a long name' => [['name' => str_repeat('ا', 101)], 'name'],
    'a NUL byte in the name' => [['name' => "a\0b"], 'name'],
    'no kind and no parent' => [['kind' => null], 'kind'],
    'an unknown kind' => [['kind' => 'transfer'], 'kind'],
    'an icon that is no name' => [['icon' => '<svg>'], 'icon'],
    'a colour by name' => [['color' => 'red'], 'color'],
    'a colour with a line break' => [['color' => "#AABBCC\n1"], 'color'],
    'an unknown budget group' => [['budget_group' => 'luxury'], 'budget_group'],
    'a budget group on income' => [['kind' => 'income', 'budget_group' => 'needs'], 'budget_group'],
    'a parent that is no id' => [['parent_id' => 'food'], 'parent_id'],
    'a parent that does not exist' => [['parent_id' => '01jabcdefghjkmnpqrstvwxyz0'], 'parent_id'],
]);

it('keeps two levels and one kind in a family', function () {
    $food = ($this->default)('food');
    $groceries = ($this->default)('groceries');
    $salary = ($this->default)('salary');
    $post = fn (array $data) => ($this->client)()->postJson('/api/v1/categories', ['name' => 'X', ...$data]);
    $patch = fn (string $id, array $data) => ($this->client)()->patchJson("/api/v1/categories/{$id}", $data);

    // A child is no parent.
    $post(['parent_id' => $groceries->id])->assertValidationFailed(['parent_id'])->assertContract();
    // A child has the kind of its parent.
    $post(['parent_id' => $food->id, 'kind' => 'income'])->assertValidationFailed(['parent_id'])->assertContract();
    $patch($groceries->id, ['kind' => 'income'])->assertValidationFailed(['kind'])->assertContract();
    $patch($groceries->id, ['parent_id' => $salary->id])->assertValidationFailed(['parent_id'])->assertContract();

    $single = ($this->make)(['kind' => 'expense']);
    // Nothing goes inside itself, inside its own child, or inside a child.
    $patch($single['id'], ['parent_id' => $single['id']])->assertValidationFailed(['parent_id'])->assertContract();
    $patch($food->id, ['parent_id' => $groceries->id])->assertValidationFailed(['parent_id'])->assertContract();
    $patch($single['id'], ['parent_id' => $groceries->id])->assertValidationFailed(['parent_id'])->assertContract();
    // A parent with children goes nowhere and keeps its kind.
    $patch($food->id, ['parent_id' => $single['id']])->assertValidationFailed(['parent_id'])->assertContract();
    $patch($food->id, ['kind' => 'income'])->assertApiError(409, 'category_has_children')->assertContract();

    expect(($this->row)($food->id)->parent_id)->toBeNull()->and(($this->row)($groceries->id)->parent_id)->toBe($food->id);
});

it('moves a category, and changes its kind while nothing uses it', function () {
    $food = ($this->default)('food');
    $salary = ($this->default)('salary');
    $single = ($this->make)(['kind' => 'expense', 'budget_group' => 'wants']);
    $patch = fn (array $data) => ($this->client)()->patchJson("/api/v1/categories/{$single['id']}", $data)->assertOk()->assertContract();

    $patch(['parent_id' => $food->id])->assertJsonPath('data.parent_id', $food->id)->assertJsonPath('data.sort', 4);
    $patch(['parent_id' => $salary->id, 'kind' => 'income'])
        ->assertJsonPath('data.kind', 'income')->assertJsonPath('data.budget_group', null)->assertJsonPath('data.sort', 3);
    $patch(['parent_id' => null])->assertJsonPath('data.parent_id', null)->assertJsonPath('data.kind', 'income');
    $patch(['kind' => 'expense', 'budget_group' => 'needs'])->assertJsonPath('data.kind', 'expense')->assertJsonPath('data.budget_group', 'needs');
    ($this->client)()->patchJson("/api/v1/categories/{$single['id']}", ['kind' => 'income', 'budget_group' => 'needs'])->assertValidationFailed(['budget_group'])->assertContract();
});

it('archives a parent with its children and restores them one by one', function () {
    $food = ($this->default)('food');
    $groceries = ($this->default)('groceries');
    $patch = fn (string $id, array $data) => ($this->client)()->patchJson("/api/v1/categories/{$id}", $data);

    $patch($food->id, ['is_archived' => true])->assertOk()->assertContract()->assertJsonPath('data.is_archived', true);
    expect(($this->row)($groceries->id)->is_archived)->toBeTrue();
    $log = Tenants::within($this->workspace, fn () => ActivityLog::query()->where('action', 'category.updated')->sole());
    expect($log->changes['children_archived'])->toHaveCount(3)->toContain($groceries->id);

    // Nothing new goes inside, and a child does not come back alone.
    ($this->client)()->postJson('/api/v1/categories', ['name' => 'X', 'parent_id' => $food->id])->assertValidationFailed(['parent_id'])->assertContract();
    $patch(($this->default)('fuel')->id, ['parent_id' => $food->id])->assertValidationFailed(['parent_id'])->assertContract();
    $patch($groceries->id, ['is_archived' => false])->assertApiError(409, 'category_parent_archived')->assertContract();
    $patch($groceries->id, ['is_archived' => false, 'parent_id' => ($this->default)('housing')->id])->assertOk()->assertJsonPath('data.is_archived', false);

    $patch($food->id, ['is_archived' => false])->assertOk();
    expect(($this->row)(($this->default)('cafes')->id)->is_archived)->toBeTrue();
    $patch(($this->default)('cafes')->id, ['is_archived' => false])->assertOk()->assertJsonPath('data.is_archived', false);
});

it('does not delete a category with children', function () {
    $food = ($this->default)('food');

    ($this->client)()->deleteJson("/api/v1/categories/{$food->id}")->assertApiError(409, 'category_has_children')->assertContract();

    expect(($this->row)($food->id))->not->toBeNull();
});

it('has an end to the number of categories', function () {
    Tenants::within($this->workspace, function () {
        $have = Category::query()->count();
        $template = Category::query()->where('default_key', 'food')->sole()->getAttributes();
        Category::query()->insert(array_map(fn (int $i) => [...$template, 'id' => (new Category)->newUniqueId(), 'default_key' => null], range(1, Category::MAX_PER_WORKSPACE - $have)));
    });

    ($this->client)()->postJson('/api/v1/categories', ['name' => 'X', 'kind' => 'expense'])->assertApiError(409, 'category_limit_reached')->assertContract()
        ->assertJsonPath('error.details.limit', 500);
});

it('needs a sign-in and a workspace', function (string $method, string $uri) {
    $this->json($method, $uri)->assertApiError(401, 'unauthenticated')->assertContract();

    ($this->client)(Tenants::workspace()->owner)->json($method, $uri)->assertApiError(403, 'workspace_forbidden')->assertContract();
})->with([
    ['GET', '/api/v1/categories'],
    ['POST', '/api/v1/categories'],
    ['POST', '/api/v1/categories/reorder'],
    ['GET', '/api/v1/categories/01jabcdefghjkmnpqrstvwxyz0'],
    ['PATCH', '/api/v1/categories/01jabcdefghjkmnpqrstvwxyz0'],
    ['DELETE', '/api/v1/categories/01jabcdefghjkmnpqrstvwxyz0'],
    ['GET', '/api/v1/tags'],
    ['POST', '/api/v1/tags'],
    ['GET', '/api/v1/tags/01jabcdefghjkmnpqrstvwxyz0'],
    ['PATCH', '/api/v1/tags/01jabcdefghjkmnpqrstvwxyz0'],
    ['DELETE', '/api/v1/tags/01jabcdefghjkmnpqrstvwxyz0'],
]);

it('answers 404 for an id that is none', function () {
    foreach (['nonsense', '%00', '01JABCDEFGHJKMNPQRSTVWXYZ0'] as $id) {
        ($this->client)()->getJson('/api/v1/categories/'.$id)->assertApiError(404, 'not_found');
        ($this->client)()->getJson('/api/v1/tags/'.$id)->assertApiError(404, 'not_found');
    }
});

it('neither reads nor changes a category of another workspace', function () {
    $other = Tenants::workspace();
    $theirs = Tenants::within($other, fn () => Category::query()->where('default_key', 'official')->sole());
    $mine = ($this->make)(['kind' => 'expense']);

    expect(($this->client)()->getJson('/api/v1/categories')->json('data.*.id'))->not->toContain($theirs->id);
    ($this->client)()->getJson("/api/v1/categories/{$theirs->id}")->assertApiError(404, 'not_found')->assertContract();
    ($this->client)()->patchJson("/api/v1/categories/{$theirs->id}", ['name' => 'Taken'])->assertApiError(404, 'not_found')->assertContract();
    ($this->client)()->deleteJson("/api/v1/categories/{$theirs->id}")->assertApiError(404, 'not_found')->assertContract();
    // As a parent it does not exist either.
    ($this->client)()->postJson('/api/v1/categories', ['name' => 'X', 'parent_id' => $theirs->id])->assertValidationFailed(['parent_id'])->assertContract();
    ($this->client)()->patchJson("/api/v1/categories/{$mine['id']}", ['parent_id' => $theirs->id])->assertValidationFailed(['parent_id'])->assertContract();
    ($this->client)()->postJson('/api/v1/categories/reorder', ['ids' => [$theirs->id]])->assertValidationFailed(['ids'])->assertContract();

    expect(Tenants::within($other, fn () => $theirs->refresh())->name)->not->toBe('Taken');
});

it('lets a viewer read and nothing else', function () {
    $viewer = Tenants::member($this->workspace, Role::VIEWER);
    $food = ($this->default)('food');

    ($this->client)($viewer)->getJson('/api/v1/categories')->assertOk()->assertContract()->assertJsonPath('data.0.can', ['update' => false, 'archive' => false, 'delete' => false]);
    ($this->client)($viewer)->getJson("/api/v1/categories/{$food->id}")->assertOk();
    ($this->client)($viewer)->postJson('/api/v1/categories', ['name' => 'X', 'kind' => 'expense'])->assertApiError(403, 'forbidden')->assertContract();
    ($this->client)($viewer)->patchJson("/api/v1/categories/{$food->id}", ['name' => 'X'])->assertApiError(403, 'forbidden')->assertContract();
    ($this->client)($viewer)->deleteJson("/api/v1/categories/{$food->id}")->assertApiError(403, 'forbidden')->assertContract();
    ($this->client)($viewer)->postJson('/api/v1/categories/reorder', ['ids' => [$food->id]])->assertApiError(403, 'forbidden')->assertContract();
});

it('shows nothing to a role without the permission', function () {
    $outsider = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Nothing', []));

    ($this->client)($outsider)->getJson('/api/v1/categories')->assertApiError(403, 'forbidden')->assertContract();
    ($this->client)($outsider)->getJson('/api/v1/categories/'.($this->default)('food')->id)->assertApiError(403, 'forbidden')->assertContract();
});

it('lets a member add categories and change their own ones only', function () {
    $member = Tenants::member($this->workspace);
    $admin = Tenants::member($this->workspace, Role::ADMIN);
    $food = ($this->default)('food');
    $own = ($this->make)(['kind' => 'expense'], $member);
    expect($own['can'])->toBe(['update' => true, 'archive' => true, 'delete' => true]);

    ($this->client)($member)->patchJson("/api/v1/categories/{$own['id']}", ['name' => 'Mine'])->assertOk()->assertContract();
    ($this->client)($member)->postJson('/api/v1/categories', ['name' => 'Baby food', 'parent_id' => $food->id])->assertCreated();
    // The default ones and other people's need `manage`, and so does the order.
    ($this->client)($member)->getJson("/api/v1/categories/{$food->id}")->assertJsonPath('data.can', ['update' => false, 'archive' => false, 'delete' => false]);
    ($this->client)($member)->patchJson("/api/v1/categories/{$food->id}", ['name' => 'X'])->assertApiError(403, 'forbidden');
    ($this->client)($member)->deleteJson('/api/v1/categories/'.($this->default)('gas')->id)->assertApiError(403, 'forbidden');
    ($this->client)($member)->postJson('/api/v1/categories/reorder', ['ids' => [$own['id']]])->assertApiError(403, 'forbidden')->assertContract();

    // A parent of theirs with somebody else's category inside is not theirs alone to archive.
    $foreign = ($this->make)(['parent_id' => $own['id']]);
    ($this->client)($member)->patchJson("/api/v1/categories/{$own['id']}", ['is_archived' => true])->assertApiError(403, 'forbidden')->assertContract();
    ($this->client)($admin)->patchJson("/api/v1/categories/{$foreign['id']}", ['name' => 'Moved', 'parent_id' => null])->assertOk();
    ($this->client)($member)->patchJson("/api/v1/categories/{$own['id']}", ['is_archived' => true])->assertOk();
    ($this->client)($member)->deleteJson("/api/v1/categories/{$own['id']}")->assertNoContent();
});

it('keeps the categories of a user who is gone', function () {
    $member = Tenants::member($this->workspace);
    $own = ($this->make)(['kind' => 'expense'], $member);

    $member->forceDelete();

    expect(($this->row)($own['id'])->created_by)->toBeNull();
});

it('asks for a kind when an Action creates without a parent', function () {
    expect(fn () => Tenants::within($this->workspace, fn () => app(CreateCategory::class)->handle(['name' => 'X']), as: $this->owner))
        ->toThrow(ApiException::class);
});

it('says about archiving what the change itself would answer', function () {
    $member = Tenants::member($this->workspace);
    $viewer = Tenants::member($this->workspace, Role::VIEWER);
    $empty = ($this->make)(['kind' => 'expense'], $member);
    $withOwn = ($this->make)(['kind' => 'expense'], $member);
    ($this->make)(['parent_id' => $withOwn['id']], $member);
    $withForeign = ($this->make)(['kind' => 'expense'], $member);
    $foreignChild = ($this->make)(['parent_id' => $withForeign['id']]);
    $withArchivedForeign = ($this->make)(['kind' => 'expense'], $member);
    ($this->client)()->patchJson('/api/v1/categories/'.($this->make)(['parent_id' => $withArchivedForeign['id']])['id'], ['is_archived' => true])->assertOk();
    $archived = ($this->make)(['kind' => 'expense'], $member);
    ($this->client)($member)->patchJson("/api/v1/categories/{$archived['id']}", ['is_archived' => true])->assertOk()->assertContract()->assertJsonPath('data.can.archive', true);
    $system = Tenants::within($this->workspace, fn () => Category::query()->where('system_key', 'card_interest')->sole());
    $ids = [$empty['id'], $withOwn['id'], $withForeign['id'], $foreignChild['id'], $withArchivedForeign['id'], $archived['id'], $system->id, ($this->default)('food')->id];

    foreach ([[$member, [true, true, false, false, true, true, false, false]], [$this->owner, [true, true, true, true, true, true, false, true]], [$viewer, array_fill(0, 8, false)]] as [$user, $expected]) {
        $list = ($this->client)($user)->getJson('/api/v1/categories')->assertOk()->assertContract()->collect('data')->pluck('can.archive', 'id');
        foreach ($ids as $i => $id) {
            DB::beginTransaction();
            $answer = ($this->client)($user)->patchJson("/api/v1/categories/{$id}", ['is_archived' => true])->isOk();
            DB::rollBack();

            expect($answer)->toBe($expected[$i], "PATCH {$i}")->and($list[$id])->toBe($answer, "list {$i}")
                ->and(($this->client)($user)->getJson("/api/v1/categories/{$id}")->json('data.can.archive'))->toBe($answer, "show {$i}");
        }
    }
});

it('lists the categories with as many queries for many as for few', function () {
    $member = Tenants::member($this->workspace);
    $count = function () use ($member): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        ($this->client)($member)->getJson('/api/v1/categories')->assertOk();

        return count(DB::getQueryLog());
    };
    ($this->make)(['kind' => 'expense'], $member);
    $count();
    $few = $count();
    foreach (range(1, 5) as $i) {
        ($this->make)(['kind' => 'expense', 'name' => "Own {$i}"], $member);
    }

    expect($count())->toBe($few);
});
