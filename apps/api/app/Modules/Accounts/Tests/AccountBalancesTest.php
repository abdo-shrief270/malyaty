<?php

use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Support\AccountBalances;
use App\Modules\Accounts\Support\AccountRules;
use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    $this->move = fn (array $changes) => Tenants::within($this->workspace, fn () => DB::transaction(fn () => app(AccountBalances::class)->moveMany($changes)));
    $this->balance = fn (Account $account): int => Tenants::within($this->workspace, fn () => Account::query()->findOrFail($account->id)->current_balance->amount);
});

it('moves one balance and leaves the opening balance and the log alone', function () {
    $account = Accounts::make($this->workspace, openingBalance: 1000);
    $logged = Tenants::within($this->workspace, fn () => ActivityLog::query()->count());

    $moved = Tenants::within($this->workspace, fn () => DB::transaction(fn () => app(AccountBalances::class)->move($account->id, Money::of(-2500, 'EGP'))));

    expect($moved->current_balance->amount)->toBe(-1500)->and($moved->opening_balance->amount)->toBe(1000)
        ->and(($this->balance)($account))->toBe(-1500)
        ->and(Tenants::within($this->workspace, fn () => ActivityLog::query()->count()))->toBe($logged);
});

it('moves both sides of a transfer in two currencies, and one account twice', function () {
    [$from, $to] = [Accounts::make($this->workspace, openingBalance: 5000), Accounts::make($this->workspace, ['currency' => 'USD'])];

    ($this->move)([[$to->id, Money::of(100, 'USD')], [$from->id, Money::of(-5000, 'EGP')], [$from->id, Money::of(-10, 'EGP')]]);

    expect(($this->balance)($from))->toBe(-10)->and(($this->balance)($to))->toBe(100)->and(($this->move)([]))->toBe([]);
});

it('moves the balance of an archived account and of somebody else\'s private one', function () {
    $account = Accounts::make($this->workspace, ['visibility' => 'private'], as: Tenants::member($this->workspace));
    Tenants::within($this->workspace, fn () => Account::query()->whereKey($account->id)->update(['is_archived' => true]));

    ($this->move)([[$account->id, Money::of(7, 'EGP')]]);

    expect(($this->balance)($account))->toBe(7);
});

it('refuses another currency and moves nothing', function () {
    [$first, $second] = [Accounts::make($this->workspace), Accounts::make($this->workspace)];

    expect(fn () => ($this->move)([[$first->id, Money::of(5, 'EGP')], [$second->id, Money::of(5, 'USD')]]))->toThrow(InvalidArgumentException::class)
        ->and(($this->balance)($first))->toBe(0);
});

it('refuses a balance that is too large, whatever the size of the changes', function (array $changes, ?int $expected) {
    $account = Accounts::make($this->workspace, openingBalance: 1);
    $move = fn () => ($this->move)(array_map(fn (int $change) => [$account->id, Money::of($change, 'EGP')], $changes));

    if ($expected === null) {
        expect($move)->toThrow(fn (ApiException $e) => expect([$e->status, $e->errorCode, $e->details])->toBe([422, 'balance_out_of_range', ['currency' => 'EGP']]));
        $expected = 1;
    } else {
        $move();
    }

    expect(($this->balance)($account))->toBe($expected);
})->with([
    'up to the limit' => [[AccountRules::MAX_AMOUNT - 1], AccountRules::MAX_AMOUNT],
    'one above' => [[AccountRules::MAX_AMOUNT], null],
    'far below' => [[PHP_INT_MIN], null],
    'more than an integer holds' => [[PHP_INT_MAX, PHP_INT_MAX], null],
    'large changes that take each other back' => [[PHP_INT_MAX, PHP_INT_MAX, -PHP_INT_MAX, -PHP_INT_MAX, 5], 6],
]);

it('finds no account of another workspace and no deleted one', function () {
    $theirs = Accounts::make(Tenants::workspace());
    $deleted = Accounts::make($this->workspace);
    Tenants::within($this->workspace, fn () => $deleted->delete());
    $mine = Accounts::make($this->workspace);

    foreach ([$theirs, $deleted] as $account) {
        expect(fn () => ($this->move)([[$mine->id, Money::of(1, 'EGP')], [$account->id, Money::of(1, $account->currency)]]))->toThrow(ModelNotFoundException::class);
    }
    expect(($this->balance)($mine))->toBe(0);
});
