<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Categories\Models\Category;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    Carbon::setTestNow('2026-03-15 10:00:00');
    Rates::feed('2026-03-01', ['EGP' => '50']);
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    $this->account = Accounts::make($this->workspace, ['name' => 'Wallet']);
    $this->dollars = Accounts::make($this->workspace, ['name' => 'Dollars', 'currency' => 'USD']);
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
    $this->list = fn (array $query = [], $user = null) => ($this->client)($user)->getJson('/api/v1/transactions?'.http_build_query($query));
    $this->ids = fn (array $filter, $user = null): array => ($this->list)(['filter' => $filter], $user)->assertOk()->assertContract()->json('data.*.id');
});

it('lists the newest day first, in pages, with the totals of all of them', function () {
    $days = ['2026-03-10', '2026-03-12', '2026-03-10', '2026-03-11', '2026-03-12'];
    $rows = array_map(fn (string $day) => Transactions::expense($this->workspace, $this->account, 100, ['occurred_on' => $day]), $days);
    Transactions::income($this->workspace, $this->dollars, 100, ['occurred_on' => '2026-03-09']);
    $expected = [$rows[4]->id, $rows[1]->id, $rows[3]->id, $rows[2]->id, $rows[0]->id];

    $totals = ['income' => money(5000), 'expense' => money(500), 'net' => money(4500)];
    $seen = [];
    $cursor = null;
    do {
        $page = ($this->list)(['limit' => 2, ...($cursor === null ? [] : ['cursor' => $cursor])])->assertOk()->assertContract()->assertJsonPath('meta.totals', $totals);
        $seen = [...$seen, ...$page->json('data.*.id')];
        $cursor = $page->json('meta.next_cursor');
    } while ($cursor !== null);
    expect(array_slice($seen, 0, 5))->toBe($expected)->and($seen)->toHaveCount(6);
});

it('answers an empty list with nothing in the totals', function () {
    ($this->list)()->assertOk()->assertContract()->assertJsonPath('data', [])->assertJsonPath('meta.totals.net', money(0));
});

it('filters', function () {
    $food = categoryOf($this->workspace);
    $restaurants = categoryOf($this->workspace, 'Restaurants', parent: $food);
    $salary = categoryOf($this->workspace, 'Salary', Category::INCOME);
    $contact = contactOf($this->workspace);
    $tag = tagOf($this->workspace, 'trip');

    $lunch = Transactions::expense($this->workspace, $this->account, 3000, ['occurred_on' => '2026-03-02', 'lines' => [['category_id' => $restaurants->id]], 'description' => 'غداء في الإسكندرية', 'tag_ids' => [$tag->id]])->id;
    $mixed = Transactions::expense($this->workspace, $this->account, 5000, ['occurred_on' => '2026-03-03', 'lines' => [['category_id' => $food->id, 'amount' => Money::of(4000, 'EGP')], ['amount' => Money::of(1000, 'EGP'), 'note' => 'Parking 100%']]])->id;
    $pay = Transactions::income($this->workspace, $this->account, 90000, ['occurred_on' => '2026-03-04', 'lines' => [['category_id' => $salary->id]], 'contact_id' => $contact->id, 'source' => 'scheduled'])->id;
    $domain = Transactions::expense($this->workspace, $this->dollars, 3000, ['occurred_on' => '2026-03-05', 'description' => 'Domain'])->id;
    [$out, $in] = array_map(fn (Transaction $side) => $side->id, Transactions::transfer($this->workspace, $this->account, Accounts::make($this->workspace), 7000, ['occurred_on' => '2026-03-06']));
    $draft = Transactions::expense($this->workspace, $this->account, 1, ['occurred_on' => '2026-03-07', 'status' => 'draft'])->id;
    $pending = Transactions::expense($this->workspace, $this->account, 1, ['occurred_on' => '2026-03-08', 'status' => 'pending'])->id;
    $void = Transactions::expense($this->workspace, $this->account, 1, ['occurred_on' => '2026-03-09'])->id;
    ($this->client)()->postJson("/api/v1/transactions/{$void}/void", ['reason' => 'x'])->assertOk();

    // The two sides of a transfer are of one day; the later one is the incoming.
    expect(($this->ids)([]))->toBe([$pending, $draft, $in, $out, $domain, $pay, $mixed, $lunch])
        ->and(($this->ids)(['account_id' => strtoupper($this->dollars->id)]))->toBe([$domain])
        ->and(($this->ids)(['type' => 'transfer']))->toBe([$in, $out])
        ->and(($this->ids)(['direction' => 'in']))->toBe([$in, $pay])
        ->and(($this->ids)(['direction' => 'out', 'account_id' => $this->account->id, 'status' => 'posted']))->toBe([$out, $mixed, $lunch])
        ->and(($this->ids)(['status' => 'void']))->toBe([$void])
        ->and(($this->ids)(['status' => 'draft,pending,void']))->toBe([$void, $pending, $draft])
        // A category with its children, a child alone.
        ->and(($this->ids)(['category_id' => $food->id]))->toBe([$mixed, $lunch])
        ->and(($this->ids)(['category_id' => $restaurants->id]))->toBe([$lunch])
        ->and(($this->ids)(['uncategorised' => 'true', 'status' => 'posted']))->toBe([$domain, $mixed])
        ->and(($this->ids)(['uncategorised' => 'false', 'status' => 'posted']))->toBe([$in, $out, $pay, $lunch])
        ->and(($this->ids)(['tag_id' => $tag->id]))->toBe([$lunch])
        ->and(($this->ids)(['contact_id' => $contact->id]))->toBe([$pay])
        ->and(($this->ids)(['source' => 'scheduled']))->toBe([$pay])
        ->and(($this->ids)(['visibility' => 'private']))->toBe([])
        ->and(($this->ids)(['visibility' => 'workspace', 'type' => 'income']))->toBe([$pay])
        ->and(($this->ids)(['occurred_on' => ['from' => '2026-03-03', 'to' => '2026-03-05']]))->toBe([$domain, $pay, $mixed])
        // 30.00 in dollars is not 30.00 in pounds.
        ->and(($this->ids)(['amount' => ['currency' => 'EGP', 'from' => 3000, 'to' => 5000]]))->toBe([$mixed, $lunch])
        ->and(($this->ids)(['amount' => ['currency' => 'USD']]))->toBe([$domain])
        // Other forms of a letter, the other digits, the note of a line, and % is a character like any other.
        ->and(($this->ids)(['search' => 'الاسكندريه']))->toBe([$lunch])
        ->and(($this->ids)(['search' => 'DOMAIN']))->toBe([$domain])
        ->and(($this->ids)(['search' => 'parking ١٠٠%']))->toBe([$mixed])
        ->and(($this->ids)(['search' => 'd%n']))->toBe([])
        ->and(($this->ids)(['search' => '']))->toHaveCount(8);

    // Totals are of what matches: a transaction as a whole, posted, and no transfers.
    ($this->list)(['filter' => ['category_id' => $food->id]])->assertJsonPath('meta.totals.expense', money(8000));
    ($this->list)()->assertJsonPath('meta.totals', ['income' => money(90000), 'expense' => money(158000), 'net' => money(-68000)]);
    ($this->list)(['filter' => ['status' => 'draft']])->assertJsonPath('meta.totals.expense', money(0));
    ($this->list)(['filter' => ['type' => 'transfer']])->assertJsonPath('meta.totals.net', money(0));
});

it('refuses a filter or a cursor that is none', function (array $query, string $field) {
    ($this->list)($query)->assertValidationFailed([$field])->assertContract();
})->with([
    'a filter that is no list' => [['filter' => 'x'], 'filter'],
    'an account that is no id' => [['filter' => ['account_id' => 'x']], 'filter.account_id'],
    'an account that is a list' => [['filter' => ['account_id' => ['x']]], 'filter.account_id'],
    'a direction' => [['filter' => ['direction' => 'inflow']], 'filter.direction'],
    'a type' => [['filter' => ['type' => 'loan']], 'filter.type'],
    'a status' => [['filter' => ['status' => 'draft,gone']], 'filter.status'],
    'a status that is a list' => [['filter' => ['status' => ['draft']]], 'filter.status'],
    'a day' => [['filter' => ['occurred_on' => ['from' => '2026-02-30']]], 'filter.occurred_on.from'],
    'a day alone' => [['filter' => ['occurred_on' => '2026-02-01']], 'filter.occurred_on'],
    'an amount without a currency' => [['filter' => ['amount' => ['from' => '1']]], 'filter.amount.currency'],
    'an amount with a point' => [['filter' => ['amount' => ['currency' => 'EGP', 'from' => '1.5']]], 'filter.amount.from'],
    'a category' => [['filter' => ['category_id' => '1']], 'filter.category_id'],
    'a yes or no' => [['filter' => ['uncategorised' => 'maybe']], 'filter.uncategorised'],
    'a long search' => [['filter' => ['search' => str_repeat('x', 101)]], 'filter.search'],
    'a cursor' => [['cursor' => 'x'], 'cursor'],
    'a cursor with other values' => [['cursor' => base64_encode((string) json_encode(['occurred_on' => ['x'], 'id' => 'x', '_pointsToNextItems' => true]))], 'cursor'],
    'a cursor with a day that is none' => [['cursor' => base64_encode((string) json_encode(['occurred_on' => 'yesterday-ish', 'id' => '01jabcdefghjkmnpqrstvwxyz0', '_pointsToNextItems' => true]))], 'cursor'],
]);

it('finds nothing by what is in another workspace', function () {
    $other = Tenants::workspace();
    Transactions::expense($this->workspace, $this->account);
    expect(($this->ids)(['account_id' => Accounts::make($other)->id]))->toBe([])
        ->and(($this->ids)(['category_id' => categoryOf($other)->id]))->toBe([])
        ->and(($this->ids)(['tag_id' => tagOf($other, 'x')->id]))->toBe([]);
});

it('asks the same number of questions for one row as for many', function () {
    $category = categoryOf($this->workspace);
    $other = Accounts::make($this->workspace);
    $make = function (int $times) use ($category, $other) {
        foreach (range(1, $times) as $ignored) {
            Transactions::expense($this->workspace, $this->account, data: ['lines' => [['category_id' => $category->id]], 'contact_id' => contactOf($this->workspace)->id]);
            Transactions::transfer($this->workspace, $this->account, $other);
        }
    };
    $count = function (): int {
        DB::enableQueryLog();
        ($this->list)()->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();
        DB::flushQueryLog();

        return $queries;
    };
    $make(1);
    $count();
    $few = $count();
    $make(6);
    expect($count())->toBe($few);
});

it('shows a sum that no client can hold as the largest one it can', function () {
    foreach (range(1, 10) as $ignored) {
        $account = Accounts::make($this->workspace);
        Transactions::income($this->workspace, $account, 999_999_999_999_999);
    }
    ($this->list)()->assertOk()->assertContract()->assertJsonPath('meta.totals.income.amount', 9_007_199_254_740_991);
});
