<?php

use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Scheduled\Actions\PauseScheduledItem;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Actions\VoidTransaction;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    Carbon::setTestNow('2026-12-12 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($this->workspace, 'forecast');
    $this->bank = Accounts::make($this->workspace, ['type' => 'bank', 'name' => 'Bank'], 4625000);
    $this->client = fn ($user = null, $workspace = null) => Tenants::as($this, $user ?? $this->workspace->owner, $workspace ?? $this->workspace);
    $this->forecast = fn (string $query = '', $user = null): array => ($this->client)($user)->getJson("/api/v1/forecast?{$query}")->assertOk()->assertContract()->json('data');
});

it('has a balance for each day, the lowest one and the months', function () {
    monthly($this->workspace, $this->bank, 'Salary', 3200000, '2027-01-01', 'salary');
    monthly($this->workspace, $this->bank, 'Rent', 4000000, '2026-12-25');
    owed($this->workspace, 'receivable', 900000, '2026-12-16');

    $data = ($this->forecast)('months=2');
    $points = array_column(array_map(fn (array $point) => [$point['on'], $point['balance']['amount']], $data['points']), 1, 0);
    expect($data)->toMatchArray(['from' => '2026-12-12', 'to' => '2027-02-12', 'in_accounts' => money(4625000), 'everyday' => null, 'missing_currencies' => []])
        ->and(array_keys($points))->toBe(array_map(fn (int $day) => Carbon::parse('2026-12-12')->addDays($day)->toDateString(), range(0, 62)))
        ->and([$points['2026-12-12'], $points['2026-12-15'], $points['2026-12-16'], $points['2026-12-24'], $points['2026-12-25'], $points['2026-12-31'], $points['2027-01-01'], $points['2027-02-12']])
        ->toBe([4625000, 4625000, 5525000, 5525000, 1525000, 1525000, 4725000, 3925000])
        ->and($data['lowest'])->toBe(['on' => '2027-01-25', 'balance' => money(725000), 'next_income' => ['on' => '2027-02-01', 'title' => 'Salary']])
        ->and($data['months'])->toBe([
            ['month' => '2026-12', 'money_in' => money(900000), 'money_out' => money(4000000), 'everyday' => money(0), 'balance' => money(1525000)],
            ['month' => '2027-01', 'money_in' => money(3200000), 'money_out' => money(4000000), 'everyday' => money(0), 'balance' => money(725000)],
            ['month' => '2027-02', 'money_in' => money(3200000), 'money_out' => money(0), 'everyday' => money(0), 'balance' => money(3925000)],
        ]);
    // Three months when nothing is said, and nothing expected is one line.
    expect(($this->forecast)())->toMatchArray(['to' => '2027-03-12']);
});

it('has today as the lowest day when it only goes up', function () {
    expect(($this->forecast)('months=1')['lowest'])->toBe(['on' => '2026-12-12', 'balance' => money(4625000), 'next_income' => null]);
});

it('spends the average of the last three whole months on each day after today', function (string $variable) {
    $food = categoryOf($this->workspace);
    $spend = fn (Account $account, int $amount, string $on, array $data = []) => Transactions::expense($this->workspace, $account, $amount, ['occurred_on' => $on, 'lines' => [['category_id' => $food->id, 'amount' => Money::of($amount, 'EGP')]], ...$data]);
    $card = Accounts::make($this->workspace, ['type' => 'credit_card', 'credit_limit' => 100000000]);
    // September, October and November have 91 days.
    $spend($this->bank, 91000, '2026-09-01');
    $spend($card, 182000, '2026-11-30');
    // The month before, this one, what waits, what is kept apart and what repeats.
    $spend($this->bank, 5, '2026-08-31');
    $spend($this->bank, 5, '2026-12-01');
    $spend($this->bank, 5, '2026-10-01', ['status' => 'draft']);
    $spend(Accounts::make($this->workspace, ['include_in_safe_to_spend' => false]), 5, '2026-10-01');
    Carbon::setTestNow('2026-10-10 10:00:00');
    monthly($this->workspace, $this->bank, 'Rent', 1000, '2026-10-10', data: ['posting_mode' => 'auto']);
    Carbon::setTestNow('2026-12-12 10:00:00');
    Tenants::within($this->workspace, fn () => app(PauseScheduledItem::class)->handle(ScheduledItem::query()->sole()), as: $this->workspace->owner);

    $plain = ($this->forecast)('months=1');
    $data = ($this->forecast)("months=1&variable={$variable}");
    expect($data['everyday'])->toBe(['per_day' => money(3000), 'from' => '2026-09-01', 'to' => '2026-11-30'])
        ->and($data['points'][0])->toBe($plain['points'][0])
        ->and($plain['points'][31]['balance']['amount'] - $data['points'][31]['balance']['amount'])->toBe(31 * 3000)
        ->and(array_column(array_column($data['months'], 'everyday'), 'amount'))->toBe([19 * 3000, 12 * 3000])
        ->and(array_column($data['months'], 'money_out'))->toBe(array_column($plain['months'], 'money_out'));
})->with(['1', 'true']);

it('refuses what is no time', function (string $query, string $field) {
    ($this->client)()->getJson("/api/v1/forecast?{$query}")->assertValidationFailed([$field])->assertContract();
})->with([['months=0', 'months'], ['months=13', 'months'], ['months=x', 'months'], ['months[]=1', 'months'], ['variable=maybe', 'variable']]);

it('keeps the settings of a workspace, for who may change them', function () {
    [$viewer, $member] = [Tenants::member($this->workspace, Role::VIEWER), Tenants::member($this->workspace)];
    $put = fn (array $data, $user = null) => ($this->client)($user)->putJson('/api/v1/forecast/settings', $data);
    $full = ['card_payment' => 'full', 'with_goals' => false];
    foreach ([$viewer, $member] as $user) {
        ($this->client)($user)->getJson('/api/v1/forecast/settings')->assertOk()->assertContract()->assertJsonPath('data', [...$full, 'can' => ['update' => false]]);
        $put($full, $user)->assertApiError(403, 'forbidden')->assertContract();
    }
    foreach ([[[], ['card_payment', 'with_goals']], [['card_payment' => 'half', 'with_goals' => false], ['card_payment']], [['card_payment' => 'full', 'with_goals' => 'yes'], ['with_goals']]] as [$data, $fields]) {
        $put($data)->assertValidationFailed($fields)->assertContract();
    }
    $put(['card_payment' => 'minimum', 'with_goals' => true])->assertOk()->assertContract()->assertJsonPath('data', ['card_payment' => 'minimum', 'with_goals' => true, 'can' => ['update' => true]]);
    $put(['card_payment' => 'minimum', 'with_goals' => true])->assertOk();
    $log = DB::table('activity_log')->where('workspace_id', $this->workspace->id)->where('action', 'like', 'forecast%')->get();
    expect($log->pluck('action')->all())->toBe(['forecast_settings.updated'])->and(DB::table('forecast_settings')->count())->toBe(1);

    // Another workspace has its own.
    $other = Tenants::workspace();
    Features::enable($other, 'forecast');
    ($this->client)($other->owner, $other)->getJson('/api/v1/forecast/settings')->assertOk()->assertJsonPath('data.with_goals', false);
    ($this->client)($other->owner)->getJson('/api/v1/forecast/settings')->assertApiError(403, 'workspace_forbidden');
});

it('shows each member only what they may see', function () {
    [$mona, $viewer] = [Tenants::member($this->workspace), Tenants::member($this->workspace, Role::VIEWER)];
    Features::enable($this->workspace, 'goals');
    ($this->client)()->putJson('/api/v1/forecast/settings', ['card_payment' => 'full', 'with_goals' => true])->assertOk();
    monthly($this->workspace, $this->bank, 'Rent', 100000, '2026-12-25');
    $read = fn ($user = null) => array_map(fn (string $url) => ($this->client)($user)->getJson("/api/v1/{$url}")->assertOk()->assertContract()->getContent(), ['safe-to-spend', 'forecast?months=12&variable=1', 'forecast/settings'])
        + ['widgets' => json_encode(array_values(array_filter(($this->client)($user)->getJson('/api/v1/dashboard')->assertOk()->assertContract()->json('widgets'), fn (array $widget) => in_array($widget['key'], ['safe_to_spend', 'forecast_chart'], true))))];
    [$ownerBefore, $viewerBefore, $monaBefore] = [$read(), $read($viewer), $read($mona)];

    $secret = Accounts::make($this->workspace, ['visibility' => 'private', 'name' => 'Secret'], 777777, as: $mona);
    monthly($this->workspace, $secret, 'Secret pay', 333333, '2026-12-20', 'salary', by: $mona);
    monthly($this->workspace, $secret, 'Secret rent', 1111, '2026-12-13', by: $mona);
    Transactions::expense($this->workspace, $secret, 2222, ['status' => 'pending', 'occurred_on' => '2026-12-14'], as: $mona);
    Transactions::transfer($this->workspace, $secret, $this->bank, 4444, ['status' => 'pending', 'occurred_on' => '2026-12-15'], as: $mona);
    Transactions::expense($this->workspace, $secret, 91000, ['occurred_on' => '2026-10-01'], as: $mona);

    // The shared account gets money, which everybody sees as such, and nothing says from where.
    $waiting = fn (array $data) => array_column($data['coming_up'], 'kind');
    foreach ([null, $viewer] as $user) {
        $safe = ($this->client)($user)->getJson('/api/v1/safe-to-spend')->json('data');
        expect($safe['in_accounts'])->toBe(money(4625000))->and($safe['amount'])->toBe(money(4525000))->and($safe['until']['reason'])->toBe('month_end')->and($waiting($safe))->toContain('transfer')
            ->and(($this->forecast)('variable=1', $user)['everyday']['per_day'])->toBe(money(0));
        foreach ($read($user) as $body) {
            expect($body)->not->toContain('ecret')->not->toContain($secret->id)->not->toContain($mona->id)->not->toContain('777777')->not->toContain('333333');
        }
    }
    $mine = ($this->client)($mona)->getJson('/api/v1/safe-to-spend')->json('data');
    expect($mine)->toMatchArray(['in_accounts' => money(4625000 + 777777 - 91000), 'until' => ['on' => '2026-12-20', 'reason' => 'income', 'title' => 'Secret pay'], 'goes_out' => money(1111 + 2222)])
        // Between two accounts that count for her, it is nothing.
        ->and($waiting($mine))->not->toContain('transfer')
        ->and(($this->forecast)('variable=1', $mona)['everyday']['per_day'])->toBe(money(1000));

    // Without the transfer everything of the others is as it was.
    Tenants::within($this->workspace, fn () => app(VoidTransaction::class)->handle(Transaction::query()->where('type', 'transfer')->firstOrFail(), 'Changed my mind'), as: $mona);
    expect([$read(), $read($viewer)])->toBe([$ownerBefore, $viewerBefore])->and($read($mona))->not->toBe($monaBefore);
});

it('leaves out what a role may not see', function () {
    monthly($this->workspace, $this->bank, 'Rent', 1000, '2026-12-25');
    owed($this->workspace, 'payable', 200, '2026-12-26');
    Transactions::expense($this->workspace, $this->bank, 30, ['status' => 'pending', 'occurred_on' => '2026-12-14']);
    foreach ([[['scheduled.view'], 1000], [['dues.view', 'contacts.view'], 200], [['transactions.view'], 30], [[], 0]] as $i => [$permissions, $sum]) {
        $user = Tenants::member($this->workspace, Tenants::role($this->workspace, "Role {$i}", ['forecast.view', 'accounts.view', ...$permissions]));
        expect(($this->client)($user)->getJson('/api/v1/safe-to-spend')->assertOk()->json('data.goes_out'))->toBe(money($sum));
    }
    $none = Tenants::member($this->workspace, Tenants::role($this->workspace, 'None', ['scheduled.view']));
    foreach (['safe-to-spend', 'forecast', 'forecast/settings'] as $url) {
        ($this->client)($none)->getJson("/api/v1/{$url}")->assertApiError(403, 'forbidden')->assertContract();
    }
});

it('tells no balance and no spending to a role that may not see them', function () {
    Transactions::expense($this->workspace, $this->bank, 91000, ['occurred_on' => '2026-10-01']);
    $balance = (string) Tenants::within($this->workspace, fn () => $this->bank->refresh()->current_balance_amount);
    $blind = Tenants::member($this->workspace, Tenants::role($this->workspace, 'No accounts', ['forecast.view', 'transactions.view', 'scheduled.view', 'calendar.view']));
    foreach (['safe-to-spend', 'forecast'] as $url) {
        ($this->client)($blind)->getJson("/api/v1/{$url}")->assertApiError(403, 'forbidden')->assertContract();
    }
    ($this->client)($blind)->getJson('/api/v1/forecast/settings')->assertOk();
    $dashboard = ($this->client)($blind)->getJson('/api/v1/dashboard')->assertOk()->assertContract();
    expect(array_column($dashboard->json('widgets'), 'data', 'key'))->toMatchArray(['safe_to_spend' => null, 'forecast_chart' => null])
        ->and($dashboard->getContent())->not->toContain($balance);

    // With the accounts, and without what the average is made of.
    $half = Tenants::member($this->workspace, Tenants::role($this->workspace, 'No transactions', ['forecast.view', 'accounts.view']));
    expect(($this->forecast)('variable=1', $half)['everyday'])->toBeNull()->and(($this->forecast)('variable=1')['everyday']['per_day'])->toBe(money(1000))
        ->and(($this->forecast)('variable=1', $half)['points'])->toBe(($this->forecast)('', $half)['points']);
});

it('has widgets, and nothing when it is off', function () {
    $widgets = fn () => array_column(($this->client)()->getJson('/api/v1/dashboard')->assertOk()->assertContract()->json('widgets'), 'data', 'key');
    $shown = $widgets();
    expect($shown['safe_to_spend'])->toBe(($this->client)()->getJson('/api/v1/safe-to-spend')->json('data'))->and($shown['forecast_chart'])->toBe(($this->forecast)());
    Features::disable($this->workspace, 'planning', 'forecast');
    expect($widgets())->not->toHaveKeys(['safe_to_spend', 'forecast_chart']);
    ($this->client)()->getJson('/api/v1/safe-to-spend')->assertApiError(403, 'module_disabled')->assertContract();
});

it('keeps the settings of a workspace to itself in the database, and works as the role of production', function () {
    $other = Tenants::workspace();
    foreach ([$this->workspace, $other] as $workspace) {
        Features::enable($workspace, 'forecast');
        ($this->client)($workspace->owner, $workspace)->putJson('/api/v1/forecast/settings', ['card_payment' => 'minimum', 'with_goals' => false])->assertOk();
    }
    monthly($this->workspace, $this->bank, 'Rent', 1000, '2026-12-25');
    RestrictedDatabaseRole::assume();
    expect(DB::table('forecast_settings')->count())->toBe(0);
    Tenants::within($this->workspace, function () use ($other) {
        expect(DB::table('forecast_settings')->pluck('workspace_id')->all())->toBe([$this->workspace->id])
            ->and(DB::table('forecast_settings')->where('workspace_id', $other->id)->delete())->toBe(0)
            ->and(fn () => DB::transaction(fn () => DB::table('forecast_settings')->insert(['id' => '01jaaaaaaaaaaaaaaaaaaaaaaa', 'workspace_id' => $other->id])))->toThrow(fn (QueryException $e) => expect($e->getCode())->toBe('42501'));
    });
    ($this->client)()->putJson('/api/v1/forecast/settings', ['card_payment' => 'full', 'with_goals' => true])->assertOk();
    expect(($this->forecast)('variable=1')['points'])->toHaveCount(91);
});
