<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Scheduled\Actions\ConfirmOccurrence;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/../../CreditCards/Tests/Helpers.php';

beforeEach(function () {
    Carbon::setTestNow('2026-12-12 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($this->workspace, 'calendar');
    $this->bank = Accounts::make($this->workspace, [], 1000000);
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
    $this->calendar = fn (string $from = '2026-12-01', string $to = '2026-12-31', $user = null): array => ($this->client)($user)->getJson("/api/v1/calendar?from={$from}&to={$to}")->assertOk()->assertContract()->json('data');
    /** [day => [title, amount, whether it is done], ...] */
    $this->short = fn (array $data): array => array_map(fn (array $day) => array_map(fn (array $entry) => [$entry['title'], ($entry['direction'] === 'in' ? 1 : -1) * $entry['amount']['amount'], $entry['is_done']], $day['entries']), array_column($data['days'], null, 'on'));
});

it('shows what was recorded and what is to come', function () {
    Carbon::setTestNow('2026-12-02 10:00:00');
    $rent = monthly($this->workspace, $this->bank, 'Rent', 1000, '2026-12-05');
    monthly($this->workspace, $this->bank, 'Water', 30, '2026-12-08');
    Carbon::setTestNow('2026-12-12 10:00:00');
    Tenants::within($this->workspace, fn () => app(ConfirmOccurrence::class)->handle(occurrenceOf($this->workspace, $rent, '2026-12-05')), as: $this->workspace->owner);
    Transactions::income($this->workspace, $this->bank, 700, ['occurred_on' => '2026-12-12', 'description' => 'Sold a chair']);
    Transactions::expense($this->workspace, $this->bank, 9, ['occurred_on' => '2026-11-30']);
    Transactions::expense($this->workspace, $this->bank, 9, ['occurred_on' => '2026-12-03', 'status' => 'draft']);
    Transactions::expense($this->workspace, $this->bank, 50, ['occurred_on' => '2026-12-15', 'status' => 'pending', 'lines' => [['category_id' => categoryOf($this->workspace, 'Food')->id, 'amount' => Money::of(50, 'EGP')]]]);
    monthly($this->workspace, $this->bank, 'Salary', 90000, '2026-12-28', 'salary');
    owed($this->workspace, 'receivable', 400, '2026-12-01');
    owed($this->workspace, 'payable', 20, '2027-01-01');

    $data = ($this->calendar)();
    expect(($this->short)($data))->toBe([
        '2026-12-05' => [['Rent', -1000, true]],
        // What is late stands under today, before what is done.
        '2026-12-12' => [['Work', 400, false], ['Water', -30, false], ['Sold a chair', 700, true]],
        '2026-12-15' => [['Food', -50, false]],
        '2026-12-28' => [['Salary', 90000, false]],
    ])->and($data)->toMatchArray(['from' => '2026-12-01', 'to' => '2026-12-31', 'today' => '2026-12-12', 'still_in' => money(90400), 'still_out' => money(80), 'missing_currencies' => []])
        ->and($data['days'][0]['entries'][0])->toMatchArray(['kind' => 'expense', 'group' => null, 'worth' => null, 'counts' => false, 'scheduled_item_id' => $rent->id, 'account_id' => $this->bank->id])
        ->and($data['days'][1]['entries'][0])->toMatchArray(['planned_on' => '2026-12-01', 'on' => '2026-12-12', 'group' => 'dues', 'counts' => true]);

    // Days before today have nothing to come, whatever was late.
    expect(($this->calendar)('2026-12-01', '2026-12-10'))->toMatchArray(['still_in' => money(0), 'still_out' => money(0)])
        ->and(array_keys(($this->short)(($this->calendar)('2026-12-01', '2026-12-10'))))->toBe(['2026-12-05'])
        ->and(($this->short)(($this->calendar)('2027-01-01', '2027-01-06')))->toBe(['2027-01-01' => [['Work', -20, false]], '2027-01-05' => [['Rent', -1000, false]]]);
});

it('names the biggest five of a day and counts the others', function () {
    foreach ([3, 9, 5, 1] as $amount) {
        Transactions::expense($this->workspace, $this->bank, $amount, ['occurred_on' => '2026-12-12', 'description' => "Done {$amount}"]);
        monthly($this->workspace, $this->bank, "Plan {$amount}", $amount * 10, '2027-01-02');
    }
    foreach ([10, 20, 30] as $amount) {
        owed($this->workspace, 'payable', $amount, '2026-12-10', "Late {$amount}");
    }
    $data = ($this->calendar)('2026-12-10', '2027-01-10');
    expect(array_column(($this->short)($data)['2026-12-12'], 0))->toBe(['Late 30', 'Late 20', 'Late 10', 'Done 9', 'Done 5'])->and($data['days'][0]['more'])->toBe(2)
        ->and(array_column(($this->short)($data)['2027-01-02'], 0))->toBe(['Plan 9', 'Plan 5', 'Plan 3', 'Plan 1'])->and($data['days'][1]['more'])->toBe(0);
});

it('has the side of a transfer that matters', function () {
    $savings = Accounts::make($this->workspace, ['include_in_safe_to_spend' => false]);
    $cash = Accounts::make($this->workspace);
    Transactions::transfer($this->workspace, $this->bank, $cash, 11, ['occurred_on' => '2026-12-03']);
    Transactions::transfer($this->workspace, $this->bank, $savings, 200, ['occurred_on' => '2026-12-04']);
    Transactions::transfer($this->workspace, $this->bank, $cash, 11, ['occurred_on' => '2026-12-13', 'status' => 'pending']);
    Transactions::transfer($this->workspace, $savings, $cash, 50, ['occurred_on' => '2026-12-14', 'status' => 'pending']);
    expect(($this->short)(($this->calendar)()))->toBe(['2026-12-04' => [[null, -200, true]], '2026-12-14' => [[null, 50, false]]]);
});

it('works while the forecast is off, and not when it is off itself', function () {
    Rates::feed('2026-12-12', ['EGP' => '50']);
    Features::disable($this->workspace, 'planning', 'forecast');
    owed($this->workspace, 'payable', 3, '2026-12-20', currency: 'USD');
    owed($this->workspace, 'payable', 3, '2026-12-21', currency: 'KWD');
    expect(($this->calendar)())->toMatchArray(['still_out' => money(150), 'missing_currencies' => ['KWD']])->and(($this->calendar)()['days'])->toHaveCount(2);
    Features::disable($this->workspace, 'calendar');
    ($this->client)()->getJson('/api/v1/calendar?from=2026-12-01&to=2026-12-31')->assertApiError(403, 'module_disabled')->assertContract();
});

it('refuses what is no time', function (string $query, string $field) {
    ($this->client)()->getJson("/api/v1/calendar?{$query}")->assertValidationFailed([$field])->assertContract();
})->with([['to=2026-12-01', 'from'], ['from=2026-12-01', 'to'], ['from=2026-12-02&to=2026-12-01', 'to'], ['from=2026-12-01&to=2027-02-01', 'to'], ['from=2026-02-30&to=2026-03-01', 'from'], ['from[]=2026-12-01&to=2026-12-02', 'from']]);

it('takes 62 days', fn () => expect(($this->calendar)('2026-12-01', '2027-01-31')['to'])->toBe('2027-01-31'));

it('shows each member only what they may see', function () {
    [$mona, $viewer] = [Tenants::member($this->workspace), Tenants::member($this->workspace, Role::VIEWER)];
    monthly($this->workspace, $this->bank, 'Rent', 1000, '2026-12-25');
    $before = [($this->calendar)(), ($this->calendar)(user: $viewer)];
    $secret = Accounts::make($this->workspace, ['visibility' => 'private'], 5000, as: $mona);
    monthly($this->workspace, $secret, 'Secret pay', 333333, '2026-12-20', 'salary', by: $mona);
    Transactions::expense($this->workspace, $secret, 77, ['occurred_on' => '2026-12-03', 'description' => 'Secret'], as: $mona);
    Transactions::expense($this->workspace, $secret, 78, ['occurred_on' => '2026-12-25', 'status' => 'pending'], as: $mona);
    expect([($this->calendar)(), ($this->calendar)(user: $viewer)])->toBe($before)
        ->and(array_keys(($this->short)(($this->calendar)(user: $mona))))->toBe(['2026-12-03', '2026-12-20', '2026-12-25']);

    // Money that came from a private account is there, and not from where.
    Transactions::transfer($this->workspace, $secret, $this->bank, 444, ['occurred_on' => '2026-12-04'], as: $mona);
    expect(json_encode(($this->calendar)()))->toContain('444')->not->toContain($secret->id)->not->toContain($mona->id)
        // For her it went from one of her accounts to another.
        ->and(json_encode(($this->calendar)(user: $mona)))->not->toContain('444');

    // A role without the accounts does not learn that there is one in another currency.
    Accounts::make($this->workspace, ['currency' => 'KWD'], 5);
    $none = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Days', ['calendar.view']));
    expect(($this->calendar)(user: $none))->toMatchArray(['days' => [], 'missing_currencies' => []])->and(($this->calendar)()['missing_currencies'])->toBe(['KWD']);
    $other = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Other', ['transactions.view']));
    ($this->client)($other)->getJson('/api/v1/calendar?from=2026-12-01&to=2026-12-31')->assertApiError(403, 'forbidden')->assertContract();
});

it('knows the day it is in the workspace', function (string $zone, string $now, string $today) {
    Carbon::setTestNow($now);
    $workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => $zone]);
    Features::enable($workspace, 'calendar');
    owed($workspace, 'payable', 5, '2026-01-01');
    RestrictedDatabaseRole::assume();
    $data = Tenants::as($this, $workspace->owner, $workspace)->getJson("/api/v1/calendar?from={$today}&to={$today}")->assertOk()->json('data');
    expect($data['today'])->toBe($today)->and(array_column($data['days'], 'on'))->toBe([$today])->and($data['days'][0]['entries'][0]['planned_on'])->toBe('2026-01-01');
})->with([
    ['Pacific/Honolulu', '2026-12-31 05:00:00', '2026-12-30'], ['Pacific/Tongatapu', '2026-12-30 12:00:00', '2026-12-31'],
    ['Africa/Cairo', '2026-04-23 21:30:00', '2026-04-23'], ['Africa/Cairo', '2026-04-24 21:30:00', '2026-04-25'],
]);

it('shows both ways of a gameya, and a card with what is on it', function () {
    Features::enable($this->workspace, 'credit_cards');
    monthly($this->workspace, $this->bank, "Gam'eya", 200, '2026-12-26', 'gameya', ['turn' => 1, 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-12-26', 'total_occurrences' => 5]]);
    $card = cardOf($this->workspace, ['statement_day' => 10, 'due_day' => 25], 690, ['name' => 'Nile Bank card']);
    monthly($this->workspace, $card, 'Fridge', 90, '2026-12-20', 'card_installment', ['schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-12-20', 'total_occurrences' => 3]]);

    $data = ($this->calendar)();
    expect(($this->short)($data))->toBe([
        '2026-12-20' => [['Fridge', -90, false]],
        '2026-12-25' => [['Nile Bank card', -690, false]],
        '2026-12-26' => [["Gam'eya", 1000, false], ["Gam'eya", -200, false]],
    ])->and($data)->toMatchArray(['still_in' => money(1000), 'still_out' => money(890)])
        ->and(($this->short)(($this->calendar)('2027-01-25', '2027-01-25')))->toBe(['2027-01-25' => [['Nile Bank card', -90, false]]]);
});
