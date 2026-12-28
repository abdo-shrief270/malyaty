<?php

use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Support\AccountRules;
use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Carbon;

beforeEach(function () {
    Carbon::setTestNow('2026-03-31 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo', 'type' => 'business']);
    $this->totals = fn (string $query = '', $user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace)
        ->getJson('/api/v1/accounts?'.$query)->assertOk()->assertContract()->json('meta.totals');
    $this->egp = fn (int $amount): array => ['amount' => $amount, 'currency' => 'EGP'];
});

it('is all zeros without accounts', function () {
    expect(($this->totals)())->toBe([
        'assets' => ($this->egp)(0), 'debts' => ($this->egp)(0), 'net' => ($this->egp)(0),
        'is_converted' => false, 'rates_on' => null, 'missing_currencies' => [],
    ]);
});

it('keeps assets and debts apart by the sign of the balance, over all pages', function () {
    Accounts::make($this->workspace, openingBalance: 100000);
    Accounts::make($this->workspace, ['type' => 'bank'], -2500);
    Accounts::make($this->workspace, ['type' => 'credit_card'], -40000);
    Accounts::make($this->workspace, ['type' => 'custody', 'holder_user_id' => $this->workspace->owner_id], 5000);
    $paidTooMuch = Accounts::make($this->workspace, ['type' => 'credit_card']);
    Tenants::within($this->workspace, fn () => Account::query()->whereKey($paidTooMuch->id)->update(['current_balance_amount' => 300]));

    foreach (['', 'limit=1'] as $query) {
        expect(($this->totals)($query))->toBe([
            'assets' => ($this->egp)(105300), 'debts' => ($this->egp)(-42500), 'net' => ($this->egp)(62800),
            'is_converted' => false, 'rates_on' => null, 'missing_currencies' => [],
        ]);
    }
    expect(($this->totals)('filter[type]=credit_card')['net'])->toBe(($this->egp)(-39700));
});

it('converts at the rate of today and says so', function () {
    Rates::feed('2026-03-29', ['KWD' => '0.31']);
    Rates::feed('2026-03-31', ['EGP' => '50', 'EUR' => '0.80']);
    Accounts::make($this->workspace, openingBalance: 1000);
    Accounts::make($this->workspace, ['currency' => 'USD'], 200);
    Accounts::make($this->workspace, ['currency' => 'USD', 'type' => 'credit_card'], -100);
    expect(($this->totals)())->toMatchArray([
        'assets' => ($this->egp)(11000), 'debts' => ($this->egp)(-5000), 'net' => ($this->egp)(6000), 'is_converted' => true, 'rates_on' => '2026-03-31',
    ]);

    // 0.310 dinars are one dollar. The oldest day of the rates counts.
    Accounts::make($this->workspace, ['currency' => 'KWD'], 310);
    expect(($this->totals)())->toMatchArray(['assets' => ($this->egp)(16000), 'rates_on' => '2026-03-29', 'missing_currencies' => []]);
    expect(($this->totals)('filter[currency]=EGP'))->toMatchArray(['assets' => ($this->egp)(1000), 'is_converted' => false, 'rates_on' => null]);

    Rates::override($this->workspace, '2026-03-31', 'USD', 'EGP', '60');
    expect(($this->totals)('filter[currency]=USD'))->toMatchArray(['net' => ($this->egp)(6000), 'rates_on' => '2026-03-31']);
});

it('names the currencies it has no rate for', function () {
    Rates::feed('2026-03-31', ['EGP' => '50']);
    Accounts::make($this->workspace, openingBalance: 1000);
    Accounts::make($this->workspace, ['currency' => 'USD'], 100);
    Accounts::make($this->workspace, ['currency' => 'XAF'], 700);
    Accounts::make($this->workspace, ['currency' => 'JPY', 'type' => 'credit_card'], -700);
    Accounts::make($this->workspace, ['currency' => 'GBP']); // Empty: nothing is missing.

    expect(($this->totals)())->toMatchArray(['net' => ($this->egp)(6000), 'is_converted' => true, 'missing_currencies' => ['JPY', 'XAF']]);
    expect(($this->totals)('filter[currency]=XAF'))->toMatchArray(['net' => ($this->egp)(0), 'is_converted' => false, 'missing_currencies' => ['XAF']]);
});

it('names a currency whose amount is too large to convert, and still lists the accounts', function () {
    Rates::feed('2026-03-31', ['EGP' => '50']);
    Accounts::make($this->workspace, openingBalance: 1000);
    Accounts::make($this->workspace, ['currency' => 'USD'], AccountRules::MAX_AMOUNT);
    Accounts::make($this->workspace, ['currency' => 'USD'], AccountRules::MAX_AMOUNT);

    expect(($this->totals)())->toMatchArray(['net' => ($this->egp)(1000), 'is_converted' => false, 'missing_currencies' => ['USD']]);
});

it('counts archived accounts only when the filter lets them in', function () {
    Accounts::make($this->workspace, openingBalance: 1000);
    $old = Accounts::make($this->workspace, openingBalance: 50);
    Tenants::as($this, $this->workspace->owner, $this->workspace)->postJson("/api/v1/accounts/{$old->id}/archive")->assertOk();

    expect(($this->totals)()['net']['amount'])->toBe(1050)
        ->and(($this->totals)('filter[is_archived]=false')['net']['amount'])->toBe(1000)
        ->and(($this->totals)('filter[is_archived]=true')['net']['amount'])->toBe(50);
});

it('does not tell about a private account through its currency', function () {
    $member = Tenants::member($this->workspace);
    Accounts::make($this->workspace, ['currency' => 'XAF', 'visibility' => 'private'], 700, $member);

    expect(($this->totals)()['missing_currencies'])->toBe([])
        ->and(($this->totals)('', $member)['missing_currencies'])->toBe(['XAF']);
});
