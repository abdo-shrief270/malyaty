<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Holdings\Testing\Metals;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/../../Holdings/Tests/Concurrent.php';
require_once __DIR__.'/Concurrent.php';
require_once __DIR__.'/Helpers.php';

// Real processes with real connections, as in ConcurrencyTest of Transactions.
beforeEach(function () {
    DB::rollBack();
    $this->travelTo('2027-02-09 09:00:00');
    Queue::fake();
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    $this->actingAs($this->workspace->owner);
    Features::enable($this->workspace, 'zakat');
    Metals::own($this->workspace, '2027-02-09', 620000);
    [$this->a, $this->b] = [Accounts::make($this->workspace, openingBalance: 60000000), Accounts::make($this->workspace, openingBalance: 40000000)];
    $this->do = fn (array $work): string => Tenants::within($this->workspace, fn () => performZakat($work), as: $this->workspace->owner);
    $this->aside = fn (array $pieces, int $pause = 0) => workAside($this->workspace, $pieces, $pause, 'performZakat', __DIR__.'/Concurrent.php');
    $this->paid = fn (): int => (int) DB::table('zakat_payments')->join('transactions', 'transactions.id', '=', 'transaction_id')->where('transactions.workspace_id', $this->workspace->id)->where('transactions.status', 'posted')->sum('transactions.base_amount');
});

afterEach(function () {
    Transactions::assertBalanced($this->workspace);
    DB::table('workspaces')->where('id', $this->workspace->id)->delete();
    DB::table('users')->where('id', $this->workspace->owner_id)->delete();
});

it('pays the same zakat once, however many pay it at once', function () {
    ($this->do)(['calculate']);
    $aside = ($this->aside)([['pay', $this->a->id]], 500);
    // From another account, so that only the zakat itself is between them.
    expect(($this->do)(['pay', $this->b->id]))->toBe('zakat_nothing_left')->and(answersOfAll($aside))->toBe(['ok'])->and(($this->paid)())->toBe(2500000);
});

it('never pays more than is due in parts', function () {
    ($this->do)(['calculate']);
    $asides = array_map(fn (int $number) => ($this->aside)(array_fill(0, 3, ['pay', $number % 2 ? $this->a->id : $this->b->id, 400000])), range(1, 4));
    $answers = array_count_values(array_merge(...array_map(answersOfAll(...), $asides)));
    expect($answers)->toEqual(['ok' => 6, 'validation_failed' => 6])->and(($this->paid)())->toBe(2400000);
});

it('does not work it out again under a payment', function () {
    ($this->do)(['calculate']);
    $aside = ($this->aside)([['pay', $this->a->id, 500]], 500);
    expect(($this->do)(['calculate']))->toBe('zakat_has_payments')->and(answersOfAll($aside))->toBe(['ok']);
});

it('keeps one calculation and one profile', function () {
    $asides = array_map(fn (int $number) => ($this->aside)([['calculate'], ['profile', $number % 2 ? 'hijri' : 'gregorian']]), range(1, 4));
    foreach ($asides as $aside) {
        expect(answersOfAll($aside))->toBe(['ok', 'ok']);
    }
    expect([DB::table('zakat_calculations')->where('workspace_id', $this->workspace->id)->count(), DB::table('zakat_profiles')->where('workspace_id', $this->workspace->id)->count()])->toBe([1, 1]);
});

it('never lets them wait for each other', function () {
    ($this->do)(['calculate']);
    $work = [['pay', $this->a->id, 1000], ['calculate'], ['cancel'], ['pay', $this->b->id, 1000], ['transfer', $this->a->id, $this->b->id, 5], ['profile', 'gregorian'], ['expense', $this->b->id, 5], ['transfer', $this->b->id, $this->a->id, 5], ['profile', 'hijri'], ['cancel']];
    $asides = array_map(fn (int $from) => ($this->aside)([...array_slice($work, $from), ...$work, ...array_slice($work, 0, $from)]), [0, 2, 4, 7]);
    $answers = array_merge(...array_map(answersOfAll(...), $asides));
    expect(count(array_keys($answers, 'ok', true)))->toBeGreaterThan(50);
});
