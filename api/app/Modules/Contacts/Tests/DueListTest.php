<?php

use App\Modules\Contacts\Actions\ChangeSettledAmount;
use App\Modules\Contacts\Models\Due;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    Carbon::setTestNow('2026-12-22 10:00:00');
    $this->workspace = Tenants::workspace(null, ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    $this->ahmed = contactOf($this->workspace, 'Ahmed');
    $this->mona = contactOf($this->workspace, 'Mona');
    $this->client = fn () => Tenants::as($this, $this->workspace->owner, $this->workspace);
    $this->make = function (string $title, $contact, int $amount, string $currency = 'EGP', array $data = [], int $settled = 0): string {
        $id = ($this->client)()->postJson('/api/v1/dues', dueData($contact, $amount, $currency, ['title' => $title, ...$data]))->assertCreated()->json('data.id');
        if ($settled > 0) {
            Tenants::within($this->workspace, fn () => app(ChangeSettledAmount::class)->handle(Due::query()->findOrFail($id), Money::of($settled, $currency)));
        }

        return $id;
    };
    $this->titles = fn (string $query) => ($this->client)()->getJson('/api/v1/dues?'.$query)->assertOk()->assertContract()->json('data.*.title');

    Rates::feed('2026-12-22', ['EGP' => '50']);
    ($this->make)('late', $this->ahmed, 10000, 'EGP', ['due_on' => '2026-12-21'], settled: 4000);
    ($this->make)('today', $this->ahmed, 2000, 'USD', ['due_on' => '2026-12-22', 'direction' => 'payable']);
    ($this->make)('someday', $this->mona, 30000);
    ($this->make)('paid', $this->mona, 5000, 'EGP', ['due_on' => '2026-12-01'], settled: 5000);
    $cancelled = ($this->make)('forgiven', $this->mona, 7000, 'EGP', ['due_on' => '2026-12-05']);
    ($this->client)()->patchJson("/api/v1/dues/{$cancelled}", ['is_cancelled' => true])->assertOk();
});

it('filters the list', function (string $query, array $titles) {
    expect(($this->titles)(str_replace('MONA', $this->mona->id, $query)))->toBe($titles);
})->with([
    'nothing' => ['', ['forgiven', 'paid', 'someday', 'today', 'late']],
    'a contact' => ['filter[contact_id]=MONA', ['forgiven', 'paid', 'someday']],
    'a direction' => ['filter[direction]=payable', ['today']],
    'a kind' => ['filter[kind]=other&filter[direction]=payable', ['today']],
    'a kind nobody has' => ['filter[kind]=invoice', []],
    'a status' => ['filter[status]=cancelled', ['forgiven']],
    'several statuses' => ['filter[status]=open,partial', ['someday', 'today', 'late']],
    'a range' => ['filter[due_on][from]=2026-12-05&filter[due_on][to]=2026-12-21', ['forgiven', 'late']],
    'from a day' => ['filter[due_on][from]=2026-12-22', ['today']],
    'overdue' => ['filter[overdue]=true', ['late']],
    'not overdue, with and without a date' => ['filter[overdue]=false', ['forgiven', 'paid', 'someday', 'today']],
    'the most urgent first' => ['sort=due_on&filter[status]=open,partial', ['late', 'today', 'someday']],
    'the most urgent last' => ['sort=-due_on&filter[status]=open,partial', ['someday', 'today', 'late']],
    'oldest first' => ['sort=created_at&filter[overdue]=0', ['today', 'someday', 'paid', 'forgiven']],
]);

it('adds up every matching due in the base currency, whatever the page', function () {
    $page = ($this->client)()->getJson('/api/v1/dues?limit=1')->assertOk()->assertContract();

    expect($page->json('data'))->toHaveCount(1)->and($page->json('meta.totals'))->toBe([
        // 100 + 300 + 50 EGP agreed, the forgiven one not counted; 60 + 300 still owed.
        'receivable' => ['amount' => ['amount' => 45000, 'currency' => 'EGP'], 'remaining' => ['amount' => 36000, 'currency' => 'EGP']],
        // 20 USD at 50.
        'payable' => ['amount' => ['amount' => 100000, 'currency' => 'EGP'], 'remaining' => ['amount' => 100000, 'currency' => 'EGP']],
        'is_converted' => true,
        'unconverted_currencies' => [],
    ]);
    ($this->client)()->getJson('/api/v1/dues?filter[contact_id]='.$this->mona->id)->assertJsonPath('meta.totals.receivable.remaining.amount', 30000)->assertJsonPath('meta.totals.is_converted', false);
    ($this->client)()->getJson('/api/v1/dues?filter[status]=settled')->assertJsonPath('meta.totals.receivable.amount.amount', 5000)->assertJsonPath('meta.totals.receivable.remaining.amount', 0);
});

it('names a currency without a rate instead of failing', function () {
    ($this->make)('no rate', $this->ahmed, 99, 'KWD');
    // At this rate it is more than an integer holds.
    Rates::feed('2026-12-22', ['IQD' => '0.00000001']);
    ($this->make)('too much', $this->ahmed, Due::MAX_AMOUNT, 'IQD');

    ($this->client)()->getJson('/api/v1/dues')->assertOk()->assertContract()
        ->assertJsonPath('meta.totals.unconverted_currencies', ['IQD', 'KWD'])->assertJsonPath('meta.totals.receivable.remaining.amount', 36000);
    ($this->client)()->getJson("/api/v1/contacts/{$this->ahmed->id}/balance")->assertOk()->assertContract()
        ->assertJsonPath('data.in_base.unconverted_currencies', ['IQD', 'KWD'])->assertJsonPath('data.in_base.net.amount', 6000 - 100000);
});

it('goes through the pages without losing a due', function (string $sort) {
    foreach (range(1, 4) as $n) {
        ($this->make)("same {$n}", $this->ahmed, 100, 'EGP', ['due_on' => $n > 2 ? '2026-12-22' : null]);
    }

    $ids = [];
    $cursor = '';
    do {
        $page = ($this->client)()->getJson("/api/v1/dues?limit=2&sort={$sort}&cursor={$cursor}")->assertOk()->assertContract();
        array_push($ids, ...$page->json('data.*.id'));
        $cursor = $page->json('meta.next_cursor');
    } while ($cursor !== null);

    expect($ids)->toHaveCount(9)->and(array_unique($ids))->toHaveCount(9);
})->with(['created_at', '-created_at', 'due_on', '-due_on']);

it('does not ask once for every row', function () {
    $count = function (string $path): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        ($this->client)()->getJson('/api/v1/'.$path)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $before = [$count('dues'), $count('contacts')];
    foreach (range(1, 5) as $n) {
        ($this->make)("more {$n}", contactOf($this->workspace, "Contact {$n}"), 100);
    }

    expect([$count('dues'), $count('contacts')])->toBe($before);
});

it('answers a forged cursor or filter with a validation error', function (string $query, string $field) {
    ($this->client)()->getJson('/api/v1/dues?'.$query)->assertValidationFailed([$field])->assertContract();
})->with([
    'no cursor at all' => ['cursor=nonsense', 'cursor'],
    'a cursor of another order' => ['sort=due_on&cursor='.(new Cursor(['id' => 'x']))->encode(), 'cursor'],
    'a cursor that is no date' => ['sort=due_on&cursor='.(new Cursor(['due_sort' => 'soon', 'id' => 'x']))->encode(), 'cursor'],
    'an unknown order' => ['sort=title', 'sort'],
    'a contact that is no id' => ['filter[contact_id]=x', 'filter.contact_id'],
    'a direction' => ['filter[direction]=up', 'filter.direction'],
    'a kind' => ['filter[kind]=gift', 'filter.kind'],
    'a status' => ['filter[status]=open,lost', 'filter.status'],
    'a list of statuses' => ['filter[status][]=open', 'filter.status'],
    'a day for a range' => ['filter[due_on]=2026-12-22', 'filter.due_on'],
    'a range of something else' => ['filter[due_on][since]=2026-12-22', 'filter.due_on'],
    'no day' => ['filter[due_on][from]=today', 'filter.due_on.from'],
    'a list of days' => ['filter[due_on][to][]=2026-12-22', 'filter.due_on.to'],
    'an unknown overdue' => ['filter[overdue]=maybe', 'filter.overdue'],
]);

it('shows the open balance of a contact by direction and currency', function () {
    ($this->make)('more', $this->ahmed, 500, 'EGP', ['direction' => 'payable']);
    ($this->make)('again', $this->ahmed, 1000, 'EGP');
    $deleted = ($this->make)('mistake', $this->ahmed, 1, 'EGP');
    ($this->client)()->deleteJson("/api/v1/dues/{$deleted}")->assertNoContent();
    $balance = [
        'receivable' => [['amount' => 7000, 'currency' => 'EGP']],
        'payable' => [['amount' => 500, 'currency' => 'EGP'], ['amount' => 2000, 'currency' => 'USD']],
    ];

    expect(($this->client)()->getJson("/api/v1/contacts/{$this->ahmed->id}/balance")->assertOk()->assertContract()->json('data'))->toBe([
        'contact_id' => $this->ahmed->id,
        ...$balance,
        'in_base' => [
            'receivable' => ['amount' => 7000, 'currency' => 'EGP'], 'payable' => ['amount' => 100500, 'currency' => 'EGP'], 'net' => ['amount' => -93500, 'currency' => 'EGP'],
            'is_converted' => true, 'unconverted_currencies' => [],
        ],
    ]);
    ($this->client)()->getJson('/api/v1/contacts')->assertOk()->assertContract()->assertJsonPath('data.0.balance', $balance)->assertJsonPath('data.1.balance', ['receivable' => [['amount' => 30000, 'currency' => 'EGP']], 'payable' => []]);
    ($this->client)()->getJson("/api/v1/contacts/{$this->ahmed->id}")->assertJsonPath('data.balance', $balance);
});

it('shows an empty balance', function () {
    $new = contactOf($this->workspace, 'New');

    ($this->client)()->getJson("/api/v1/contacts/{$new->id}/balance")->assertOk()->assertContract()
        ->assertJsonPath('data.receivable', [])->assertJsonPath('data.in_base.net', ['amount' => 0, 'currency' => 'EGP'])->assertJsonPath('data.in_base.is_converted', false);
});
