<?php

use App\Modules\Accounts\Support\AccountRules;
use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Categories\Actions\UpdateCategory;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Models\TransactionLine;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    Carbon::setTestNow('2026-03-15 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    $this->account = Accounts::make($this->workspace);
    $this->report = fn (array $query = [], $user = null) => reportFor($this, $this->workspace, $user ?? $this->workspace->owner, 'by-category', $query);
    $this->food = categoryOf($this->workspace);
    $this->out = categoryOf($this->workspace, 'Restaurants', parent: $this->food);
    $this->spend = fn (array $lines, array $data = []) => Transactions::expense($this->workspace, $this->account, array_sum(array_column($lines, 1)), [
        'lines' => array_map(fn (array $line) => ['category_id' => $line[0]?->id, 'amount' => Money::of($line[1], 'EGP')], $lines), ...$data,
    ]);
});

it('is empty before there is anything', function () {
    expect(($this->report)())->toBe([
        'period' => ['from' => '2026-03-01', 'to' => '2026-03-31'], 'type' => 'expense',
        'previous' => ['from' => '2026-02-01', 'to' => '2026-02-15', 'total' => money(0)], 'total' => money(0), 'categories' => [],
    ]);
});

it('counts lines, in their parents, with one entry for those without a category', function () {
    $market = categoryOf($this->workspace, 'Market', parent: $this->food);
    $rent = categoryOf($this->workspace, 'Rent');
    ($this->spend)([[$this->out, 3000], [$this->food, 1000], [null, 500]]);
    ($this->spend)([[$this->out, 1000], [$market, 2000]]);
    ($this->spend)([[$rent, 2500]]);
    Tenants::within($this->workspace, fn () => app(UpdateCategory::class)->handle($market, ['is_archived' => true]), as: $this->workspace->owner);
    Transactions::income($this->workspace, $this->account, 90000, ['lines' => [['category_id' => ($salary = categoryOf($this->workspace, 'Salary', 'income'))->id]]]);
    Transactions::transfer($this->workspace, $this->account, Accounts::make($this->workspace), 7777);

    $report = ($this->report)();
    expect(namedEntries($report['categories']))->toBe([
        'Food' => [7000, 7000, 1000, ['Restaurants' => 4000, 'Market' => 2000]],
        'Rent' => [2500, 2500, 2500, []],
        '-' => [500, 500, 500, []],
    ])->and($report['total'])->toBe(money(10000))
        ->and($report['categories'][0]['children'][1])->toBe(['category' => ['id' => $market->id, 'name' => 'Market', 'icon' => null, 'color' => null, 'is_archived' => true], 'amount' => money(2000), 'share' => 2000]);

    expect(namedEntries(($this->report)(['type' => 'income'])['categories']))->toBe(['Salary' => [90000, 10000, 90000, []]])
        ->and(($this->report)(['filter' => ['category_id' => $salary->id]]))->toMatchArray(['type' => 'income', 'total' => money(90000)]);
});

it('narrows down to a category with its children, or to a child under its parent', function () {
    ($this->spend)([[$this->out, 3000], [$this->food, 1000], [null, 500]]);
    expect(namedEntries(($this->report)(['filter' => ['category_id' => $this->food->id]])['categories']))->toBe(['Food' => [4000, 10000, 1000, ['Restaurants' => 3000]]])
        ->and(namedEntries(($this->report)(['filter' => ['category_id' => $this->out->id]])['categories']))->toBe(['Food' => [3000, 10000, 0, ['Restaurants' => 3000]]]);
    Tenants::as($this, $this->workspace->owner, $this->workspace)->getJson("/api/v1/reports/by-category?type=income&filter[category_id]={$this->food->id}")->assertValidationFailed(['filter.category_id'])->assertContract();
});

it('narrows down to an account, a contact and a tag together', function () {
    [$other, $contact, $tag] = [Accounts::make($this->workspace), contactOf($this->workspace), tagOf($this->workspace, 'trip')];
    ($this->spend)([[$this->food, 1]]);
    ($this->spend)([[$this->food, 10]], ['contact_id' => $contact->id]);
    ($this->spend)([[$this->food, 100]], ['tag_ids' => [$tag->id]]);
    ($this->spend)([[$this->food, 1000]], ['contact_id' => $contact->id, 'tag_ids' => [$tag->id, tagOf($this->workspace, 'x')->id]]);
    Transactions::expense($this->workspace, $other, 10000, ['contact_id' => $contact->id, 'tag_ids' => [$tag->id]]);
    $total = fn (array $query) => ($this->report)(['filter' => $query])['total']['amount'];
    expect([$total(['contact_id' => $contact->id]), $total(['tag_id' => $tag->id]), $total(['account_id' => $other->id]), $total(['account_id' => $this->account->id, 'contact_id' => $contact->id, 'tag_id' => $tag->id])])->toBe([11010, 11100, 10000, 1000]);
});

it('compares with the period before, by the same filters', function () {
    ($this->spend)([[$this->food, 700]], ['occurred_on' => '2026-02-01']);
    ($this->spend)([[$this->food, 30]], ['occurred_on' => '2026-02-28']);
    ($this->spend)([[null, 5]], ['occurred_on' => '2026-02-28']);
    ($this->spend)([[$this->food, 9000]], ['occurred_on' => '2026-01-31']);
    ($this->spend)([[$this->food, 100]], ['occurred_on' => '2026-03-01']);
    // March has only come to its 15th, so February does too.
    expect(($this->report)()['previous'])->toBe(['from' => '2026-02-01', 'to' => '2026-02-15', 'total' => money(700)])
        ->and(($this->report)(['from' => '2026-03-01', 'to' => '2026-03-01']))->toMatchArray(['total' => money(100), 'previous' => ['from' => '2026-02-01', 'to' => '2026-02-01', 'total' => money(700)]]);
    // It is over: all of February.
    Carbon::setTestNow('2026-04-02 10:00:00');
    $march = ['from' => '2026-03-01', 'to' => '2026-03-31'];
    expect(($this->report)($march)['previous'])->toBe(['from' => '2026-02-01', 'to' => '2026-02-28', 'total' => money(735)])
        ->and(($this->report)([...$march, 'filter' => ['category_id' => $this->food->id]])['previous']['total'])->toBe(money(730));
});

it('counts only what is posted', function () {
    foreach (['draft', 'pending'] as $status) {
        ($this->spend)([[$this->food, 100]], ['status' => $status]);
    }
    $void = ($this->spend)([[$this->food, 100]]);
    Tenants::as($this, $this->workspace->owner, $this->workspace)->postJson("/api/v1/transactions/{$void->id}/void", ['reason' => 'x'])->assertOk();
    expect(($this->report)()['categories'])->toBe([]);
});

it('puts entries of one amount in the same order every time', function () {
    foreach (range(1, 6) as $i) {
        ($this->spend)([[$i === 3 ? null : categoryOf($this->workspace, "C{$i}"), 100]]);
    }
    $ids = array_map(fn (array $entry) => $entry['category']['id'] ?? '', ($this->report)()['categories']);
    $sorted = $ids;
    sort($sorted);
    expect($ids)->toBe($sorted)->and($ids)->toHaveCount(6)
        ->and(array_unique(array_column(($this->report)()['categories'], 'share')))->toBe([1667]);
});

it('stops at what a client can hold, and shares what is worth nothing', function () {
    $row = ($this->spend)([[$this->food, 100]]);
    ($this->spend)([[$this->food, 100]]);
    Tenants::within($this->workspace, fn () => TransactionLine::query()->update(['base_amount' => AccountRules::MAX_AMOUNT]));
    expect(($this->report)()['total']['amount'])->toBe(AccountRules::MAX_AMOUNT)->and(($this->report)()['categories'][0]['share'])->toBe(10000);
    Tenants::within($this->workspace, function () use ($row) {
        TransactionLine::query()->update(['base_amount' => 0]);
        Transaction::query()->whereKey($row->id)->update(['base_amount' => 0]);
    });
    expect(($this->report)())->toMatchArray(['total' => money(0)])->and(($this->report)()['categories'][0]['share'])->toBe(0);
});

it('keeps two workspaces apart, as the role of production too', function () {
    ($this->spend)([[$this->out, 700]]);
    $other = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    Transactions::expense($other, Accounts::make($other), 90);
    RestrictedDatabaseRole::assume();
    expect(($this->report)()['total'])->toBe(money(700))->and(reportFor($this, $other, $other->owner, 'by-category')['total'])->toBe(money(90))
        ->and(reportFor($this, $other, $other->owner, 'trend')['totals']['expense'])->toBe(money(90))
        ->and(reportFor($this, $other, $other->owner, 'cash-flow')['totals']['end_balance'])->toBe(money(-90));
});
