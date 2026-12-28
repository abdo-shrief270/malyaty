<?php

use App\Modules\Categories\Models\Category;
use App\Modules\Categories\Support\EntryCategories;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->workspace = Tenants::workspace();
    $this->in = fn (Closure $callback) => Tenants::within($this->workspace, $callback);
    $this->id = fn (string $key): string => ($this->in)(fn () => Category::query()->where('default_key', $key)->sole()->id);
    $this->many = fn (array $ids, string $kind = 'expense', array $current = []) => ($this->in)(fn () => app(EntryCategories::class)->many($ids, $kind, $current));
    // The messages by field of the 422.
    $this->refused = function (Closure $call): array {
        try {
            $call();
        } catch (ApiException $e) {
            expect($e->status)->toBe(422)->and($e->errorCode)->toBe('validation_failed');

            return $e->details['fields'];
        }
        $this->fail('Nothing was refused.');
    };
});

it('gives the categories of all lines by their field, in one query', function () {
    [$food, $fuel] = [($this->id)('food'), ($this->id)('fuel')];
    DB::enableQueryLog();

    $found = ($this->many)(['lines.0.category_id' => $fuel, 'lines.1.category_id' => Str::upper($food), 'lines.2.category_id' => $fuel]);

    expect(array_map(fn (Category $category) => $category->id, $found))->toBe(['lines.0.category_id' => $fuel, 'lines.1.category_id' => $food, 'lines.2.category_id' => $fuel])
        ->and(array_filter(DB::getQueryLog(), fn (array $query) => str_contains($query['query'], 'from "categories"')))->toHaveCount(1)
        ->and(($this->many)([]))->toBe([]);
});

it('names every field that is wrong, the same for a category of nobody and of another workspace', function () {
    $other = Tenants::workspace();
    $theirs = Tenants::within($other, fn () => Category::query()->where('default_key', 'food')->sole()->id);
    $archived = ($this->id)('fuel');
    ($this->in)(fn () => Category::query()->whereKey($archived)->update(['is_archived' => true]));
    $message = fn (string $key): array => [__('categories::errors.'.$key)];

    expect(($this->refused)(fn () => ($this->many)([
        'a' => ($this->id)('food'), 'b' => $theirs, 'c' => '01jabcdefghjkmnpqrstvwxyz0', 'd' => "\0", 'e' => ($this->id)('salary'), 'f' => $archived,
    ])))->toBe([
        'b' => $message('category_unknown'), 'c' => $message('category_unknown'), 'd' => $message('category_unknown'),
        'e' => $message('category_of_other_kind'), 'f' => $message('category_is_archived'),
    ]);
});

it('lets a row keep its archived category, not one of the other kind', function () {
    [$fuel, $food] = [($this->id)('fuel'), ($this->id)('food')];
    ($this->in)(fn () => Category::query()->whereKey([$fuel, $food])->update(['is_archived' => true]));
    $one = fn (string $id, string $kind, ?string $current) => ($this->in)(fn () => app(EntryCategories::class)->one($id, $kind, 'category', $current));

    expect($one($fuel, 'expense', $fuel)->id)->toBe($fuel)
        ->and(array_keys(($this->refused)(fn () => $one($food, 'expense', $fuel))))->toBe(['category'])
        ->and(array_keys(($this->refused)(fn () => $one($fuel, 'expense', null))))->toBe(['category'])
        ->and(array_keys(($this->refused)(fn () => $one($fuel, 'income', $fuel))))->toBe(['category'])
        ->and(($this->many)(['x' => $fuel, 'y' => $food], current: [$food, $fuel]))->toHaveCount(2);
});

it('works as the role the application has in production', function () {
    $food = ($this->id)('food');
    RestrictedDatabaseRole::assume();

    expect(($this->many)(['x' => $food])['x']->id)->toBe($food);
});
