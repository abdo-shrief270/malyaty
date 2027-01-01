<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Planning\Models\Scenario;
use App\Modules\Scheduled\Actions\DeleteScheduledItem;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../../Forecast/Tests/Helpers.php';

beforeEach(function () {
    Carbon::setTestNow('2026-12-12 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($this->workspace, 'planning');
    $this->bank = Accounts::make($this->workspace, ['name' => 'Bank'], 1000000);
    $this->client = fn ($user = null, $workspace = null) => Tenants::as($this, $user ?? $this->workspace->owner, $workspace ?? $this->workspace)->withHeader('Idempotency-Key', uniqid());
    $this->post = fn (array $adjustments, $user = null, string $name = 'Try') => ($this->client)($user)->postJson('/api/v1/scenarios', ['name' => $name, 'adjustments' => $adjustments]);
    $this->try = fn (array $adjustments, array $more = [], $user = null): array => ($this->client)($user)->postJson('/api/v1/scenarios/preview', ['adjustments' => $adjustments, ...$more])->assertOk()->assertContract()->json('data');
    /** By how much the changes move the balance, on the days on which that differs from the day before. */
    $this->steps = function (array $data): array {
        $steps = [];
        $last = 0;
        foreach ($data['points'] as $point) {
            $by = $point['with_changes']['amount'] - $point['balance']['amount'];
            $steps += $by === $last ? [] : [$point['on'] => $by];
            $last = $by;
        }

        return $steps;
    };
    $this->purchase = ['type' => 'purchase', 'title' => 'Laptop', 'on' => '2026-12-20', 'amount' => money(300000)];
});

it('keeps, shows, changes and deletes a scenario', function () {
    $rent = monthly($this->workspace, $this->bank, 'Rent', 100000, '2026-12-25');
    $changes = [
        $this->purchase,
        ['type' => 'change_item', 'item_id' => strtoupper($rent->id), 'from' => '2027-01', 'amount' => money(150000)],
        ['type' => 'monthly', 'direction' => 'in', 'on' => '2026-12-31', 'amount' => money(7)],
    ];
    $created = ($this->post)($changes)->assertCreated()->assertContract();
    $id = $created->json('data.id');
    expect($created->json('data'))->toEqual([
        'id' => $id, 'name' => 'Try', 'adjustments' => [$this->purchase, [...$changes[1], 'item_id' => $rent->id], [...$changes[2], 'title' => null]],
        'items' => [['id' => $rent->id, 'title' => 'Rent']], 'outcome' => null, 'can' => ['update' => true, 'delete' => true], 'created_at' => '2026-12-12T10:00:00Z',
    ]);
    ($this->client)()->getJson("/api/v1/scenarios/{$id}")->assertOk()->assertContract()->assertJsonPath('data.items.0.title', 'Rent');

    $forecast = ($this->client)()->getJson("/api/v1/scenarios/{$id}/forecast?months=2&variable=1")->assertOk()->assertContract()->json('data');
    expect($forecast)->toEqual(($this->try)($changes, ['months' => 2, 'variable' => true]))
        ->and(($this->steps)($forecast))->toBe(['2026-12-20' => -300000, '2026-12-31' => -299993, '2027-01-25' => -349993, '2027-01-31' => -349986])
        ->and($forecast)->toMatchArray([
            'from' => '2026-12-12', 'to' => '2027-02-12', 'ignored' => [], 'missing_currencies' => [], 'difference' => ['lowest' => money(-349993), 'end' => money(-349986)],
            'lowest' => ['on' => '2027-01-25', 'balance' => money(800000), 'next_income' => null],
            'lowest_with_changes' => ['on' => '2027-01-25', 'balance' => money(450007), 'next_income' => ['on' => '2027-01-31', 'title' => null]],
        ])->and($forecast['everyday']['per_day'])->toBe(money(0));

    $other = ($this->post)([['type' => 'leave_out', 'item_id' => $rent->id]], name: 'Move out')->assertCreated()->json('data.id');
    $list = ($this->client)()->getJson('/api/v1/scenarios?months=2&variable=0')->assertOk()->assertContract()->json('data');
    expect(array_column($list, 'id'))->toBe([$other, $id])
        ->and($list[1]['outcome'])->toBe(['lowest' => $forecast['lowest_with_changes'], 'difference' => $forecast['difference'], 'ignored' => []])
        ->and($list[0]['outcome']['difference'])->toBe(['lowest' => money(200000), 'end' => money(200000)])
        ->and($list[0]['outcome']['lowest'])->toBe(['on' => '2026-12-12', 'balance' => money(1000000), 'next_income' => null]);

    ($this->client)()->patchJson("/api/v1/scenarios/{$id}", ['name' => 'Laptop only', 'adjustments' => [$this->purchase]])->assertOk()->assertContract()->assertJsonPath('data.name', 'Laptop only')->assertJsonCount(1, 'data.adjustments');
    ($this->client)()->patchJson("/api/v1/scenarios/{$id}", ['name' => 'Laptop only'])->assertOk();
    expect(logOf($this->workspace, $id)->pluck('action')->all())->toBe(['forecast_scenario.created', 'forecast_scenario.updated']);

    ($this->client)()->deleteJson("/api/v1/scenarios/{$id}")->assertNoContent()->assertContract();
    foreach ([['getJson', ''], ['patchJson', ''], ['deleteJson', ''], ['getJson', '/forecast']] as [$method, $more]) {
        ($this->client)()->{$method}("/api/v1/scenarios/{$id}{$more}", $method === 'patchJson' ? ['name' => 'X'] : [])->assertApiError(404, 'not_found')->assertContract();
    }
});

it('stores nothing when it only tries', function () {
    $tables = ['forecast_scenarios', 'transactions', 'scheduled_items', 'activity_log'];
    $count = fn () => array_map(fn (string $table) => DB::table($table)->count(), $tables);
    $before = $count();
    expect(($this->steps)(($this->try)([$this->purchase])))->toBe(['2026-12-20' => -300000])->and($count())->toBe($before);
});

it('changes an item from a month on, or leaves all of it out', function () {
    Carbon::setTestNow('2026-11-20 10:00:00');
    $late = monthly($this->workspace, $this->bank, 'Rent', 1000, '2026-11-28');
    $pay = monthly($this->workspace, $this->bank, 'Salary', 90000, '2026-12-15', 'salary');
    Carbon::setTestNow('2026-12-12 10:00:00');
    $this->artisan('scheduled:process --all')->assertSuccessful();
    $change = fn ($item, string $from, int $amount): array => ($this->steps)(($this->try)([['type' => 'change_item', 'item_id' => $item->id, 'from' => $from, 'amount' => money($amount)]], ['months' => 2]));
    expect($change($late, '2026-12', 1500))->toBe(['2026-12-28' => -500, '2027-01-28' => -1000])
        // That of November is late and stands under today.
        ->and($change($late, '2026-11', 1500))->toBe(['2026-12-12' => -500, '2026-12-28' => -1000, '2027-01-28' => -1500])
        ->and($change($pay, '2027-01', 60000))->toBe(['2027-01-15' => -30000])
        ->and($change($pay, '2028-01', 60000))->toBe([])
        ->and(($this->steps)(($this->try)([['type' => 'leave_out', 'item_id' => $late->id]], ['months' => 1])))->toBe(['2026-12-12' => 1000, '2026-12-28' => 2000]);
});

it('adds something new each month', function () {
    $rent = ['type' => 'monthly', 'title' => 'Gym', 'direction' => 'out', 'on' => '2026-10-31', 'amount' => money(100)];
    expect(($this->steps)(($this->try)([$rent])))->toBe(['2026-12-31' => -100, '2027-01-31' => -200, '2027-02-28' => -300]);
    // A new income is one to wait for.
    $data = ($this->try)([$this->purchase, [...$rent, 'direction' => 'in', 'title' => 'Side job']]);
    expect($data['lowest_with_changes'])->toBe(['on' => '2026-12-20', 'balance' => money(700000), 'next_income' => ['on' => '2026-12-31', 'title' => 'Side job']])->and($data['lowest']['next_income'])->toBeNull();
});

it('ignores what has no effect, and names it', function () {
    Rates::feed('2026-12-12', ['EGP' => '50']);
    $rent = monthly($this->workspace, $this->bank, 'Rent', 1000, '2026-12-25');
    $changes = [
        ['type' => 'leave_out', 'item_id' => $rent->id],
        [...$this->purchase, 'on' => '2026-12-11'],
        [...$this->purchase, 'amount' => money(5, 'KWD')],
        [...$this->purchase, 'amount' => money(5, 'USD')],
        // Later than the forecast goes.
        [...$this->purchase, 'on' => '2027-06-01'],
    ];
    $id = ($this->post)($changes)->assertCreated()->json('data.id');
    $ignored = fn () => ($this->client)()->getJson("/api/v1/scenarios/{$id}/forecast")->assertOk()->assertContract()->json('data.ignored');
    $others = [['index' => 1, 'reason' => 'day_passed'], ['index' => 2, 'reason' => 'rate_missing']];
    expect($ignored())->toBe($others);

    Tenants::within($this->workspace, fn () => app(DeleteScheduledItem::class)->handle($rent), as: $this->workspace->owner);
    expect($ignored())->toBe([['index' => 0, 'reason' => 'item_missing'], ...$others]);
    $shown = ($this->client)()->getJson('/api/v1/scenarios')->assertOk()->assertContract()->json('data.0');
    expect($shown['items'])->toBe([])->and($shown['outcome'])->toMatchArray(['ignored' => $ignored(), 'difference' => ['lowest' => money(-250), 'end' => money(-250)]]);

    // It may stay in this one, and go into no other.
    ($this->client)()->patchJson("/api/v1/scenarios/{$id}", ['adjustments' => $changes])->assertOk()->assertContract();
    ($this->post)([$changes[0]])->assertValidationFailed(['adjustments.0.item_id'])->assertContract();
    expect(($this->try)([$changes[0]])['ignored'])->toBe([['index' => 0, 'reason' => 'item_missing']]);
});

it('says when an item is in an account whose money does not count', function () {
    Features::enable($this->workspace, 'credit_cards', 'multi_currency');
    $fridge = monthly($this->workspace, Accounts::make($this->workspace, ['type' => 'credit_card', 'credit_limit' => 9000000]), 'Fridge', 20000, '2026-12-20');
    $club = monthly($this->workspace, Accounts::make($this->workspace, ['include_in_safe_to_spend' => false], 5000), 'Club', 100, '2026-12-20');
    $hosting = monthly($this->workspace, Accounts::make($this->workspace, ['currency' => 'KWD'], 5000), 'Hosting', 100, '2026-12-20');
    $rent = monthly($this->workspace, $this->bank, 'Rent', 1000, '2026-12-20');
    $change = ['type' => 'change_item', 'from' => '2026-12', 'amount' => money(5)];
    $data = ($this->try)([
        ['type' => 'leave_out', 'item_id' => $fridge->id], [...$change, 'item_id' => $club->id],
        ['type' => 'leave_out', 'item_id' => $hosting->id], ['type' => 'leave_out', 'item_id' => $rent->id],
    ], ['months' => 1]);
    expect($data['ignored'])->toBe([
        ['index' => 0, 'reason' => 'not_counted'], ['index' => 1, 'reason' => 'not_counted'], ['index' => 2, 'reason' => 'rate_missing'],
    ])->and(($this->steps)($data))->toBe(['2026-12-20' => 1000]);
});

it('refuses what is no list of changes', function (mixed $adjustments, string $field) {
    foreach (['scenarios' => ['name' => 'X'], 'scenarios/preview' => []] as $url => $more) {
        ($this->client)()->postJson("/api/v1/{$url}", [...$more, 'adjustments' => $adjustments])->assertValidationFailed([$field])->assertContract();
    }
})->with(function () {
    $purchase = ['type' => 'purchase', 'on' => '2026-12-20', 'amount' => ['amount' => 5, 'currency' => 'EGP']];
    $item = ['type' => 'leave_out', 'item_id' => '01jaaaaaaaaaaaaaaaaaaaaaaa'];

    return [
        'nothing' => [null, 'adjustments'], 'an empty list' => [[], 'adjustments'], 'a text' => ['x', 'adjustments'], 'an object' => [['a' => $purchase], 'adjustments'],
        'too many' => [array_fill(0, 21, $purchase), 'adjustments'], 'a text in it' => [['x'], 'adjustments.0'], 'no type' => [[['on' => '2026-12-20']], 'adjustments.0.type'],
        'another type' => [[$purchase, ['type' => 'x']], 'adjustments.1.type'], 'a list as the type' => [[['type' => ['purchase']]], 'adjustments.0.type'],
        'a field of another type' => [[[...$purchase, 'item_id' => $item['item_id']]], 'adjustments.0'], 'no day' => [[[...$purchase, 'on' => null]], 'adjustments.0.on'],
        'no such day' => [[[...$purchase, 'on' => '2026-02-30']], 'adjustments.0.on'], 'nothing to pay' => [[[...$purchase, 'amount' => ['amount' => 0, 'currency' => 'EGP']]], 'adjustments.0.amount'],
        'no such currency' => [[[...$purchase, 'amount' => ['amount' => 5, 'currency' => 'XXX']]], 'adjustments.0.amount.currency'],
        'no number' => [[[...$purchase, 'amount' => ['amount' => 5.5, 'currency' => 'EGP']]], 'adjustments.0.amount'], 'too much' => [[[...$purchase, 'amount' => ['amount' => PHP_INT_MAX, 'currency' => 'EGP']]], 'adjustments.0.amount.amount'],
        'two lines' => [[[...$purchase, 'title' => "a\nb"]], 'adjustments.0.title'], 'no direction' => [[[...$purchase, 'type' => 'monthly']], 'adjustments.0.direction'],
        'no month' => [[['type' => 'change_item', 'item_id' => $item['item_id'], 'from' => '2026-13', 'amount' => $purchase['amount']]], 'adjustments.0.from'],
        'an item twice' => [[$item, $purchase, [...$item, 'item_id' => strtoupper($item['item_id'])]], 'adjustments.2.item_id'],
    ];
});

it('is one member\'s own, and says nothing about the others', function () {
    [$mona, $viewer] = [Tenants::member($this->workspace), Tenants::member($this->workspace, Role::VIEWER)];
    $secret = Accounts::make($this->workspace, ['visibility' => 'private'], 555555, as: $mona);
    $item = monthly($this->workspace, $secret, 'Secret rent', 4321, '2026-12-20', by: $mona);
    $leave = ['type' => 'leave_out', 'item_id' => $item->id];
    $before = ($this->client)()->getJson('/api/v1/activity?limit=100')->assertOk()->json('data');
    $id = ($this->post)([$leave], $mona, 'Secret plan')->assertCreated()->json('data.id');
    ($this->client)($mona)->patchJson("/api/v1/scenarios/{$id}", ['name' => 'Secret plan 2'])->assertOk();
    expect(($this->steps)(($this->client)($mona)->getJson("/api/v1/scenarios/{$id}/forecast?months=1")->json('data')))->toBe(['2026-12-20' => 4321]);

    foreach ([$this->workspace->owner, $viewer] as $user) {
        ($this->client)($user)->getJson('/api/v1/scenarios')->assertOk()->assertExactJson(['data' => []]);
        ($this->client)($user)->getJson("/api/v1/scenarios/{$id}")->assertApiError(404, 'not_found');
        ($this->client)($user)->getJson("/api/v1/scenarios/{$id}/forecast")->assertApiError(404, 'not_found');
        // The same as for an item that does not exist.
        $tried = ($this->try)([$leave], ['months' => 1], $user);
        expect($tried)->toBe(($this->try)([['type' => 'leave_out', 'item_id' => '01jaaaaaaaaaaaaaaaaaaaaaaa']], ['months' => 1], $user))->and($tried['points'][0]['balance'])->toBe(money(1000000));
    }
    ($this->client)()->patchJson("/api/v1/scenarios/{$id}", ['name' => 'X'])->assertApiError(404, 'not_found');
    ($this->client)()->deleteJson("/api/v1/scenarios/{$id}")->assertApiError(404, 'not_found');
    expect(($this->post)([$leave])->assertValidationFailed(['adjustments.0.item_id'])->json())->toBe(($this->post)([[...$leave, 'item_id' => '01jaaaaaaaaaaaaaaaaaaaaaaa']])->json());
    ($this->client)($mona)->deleteJson("/api/v1/scenarios/{$id}")->assertNoContent();
    expect(($this->client)()->getJson('/api/v1/activity?limit=100')->assertOk()->json('data'))->toBe($before);
});

it('asks for the permissions, and for the item those of the scheduled items', function () {
    $viewer = Tenants::member($this->workspace, Role::VIEWER);
    $rent = monthly($this->workspace, $this->bank, 'Rent', 1000, '2026-12-25');
    ($this->post)([$this->purchase], $viewer)->assertApiError(403, 'forbidden')->assertContract();
    expect(($this->steps)(($this->try)([$this->purchase], user: $viewer)))->toBe(['2026-12-20' => -300000]);
    $none = Tenants::member($this->workspace, Tenants::role($this->workspace, 'None', ['forecast.view']));
    ($this->client)($none)->getJson('/api/v1/scenarios')->assertApiError(403, 'forbidden')->assertContract();
    ($this->client)($none)->postJson('/api/v1/scenarios/preview', ['adjustments' => [$this->purchase]])->assertApiError(403, 'forbidden')->assertContract();
    $planner = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Planner', ['planning.view', 'planning.create', 'forecast.view', 'accounts.view']));
    ($this->post)([['type' => 'leave_out', 'item_id' => $rent->id]], $planner)->assertValidationFailed(['adjustments.0.item_id']);
    $id = ($this->post)([$this->purchase], $planner)->assertCreated()->assertJsonPath('data.can', ['update' => false, 'delete' => false])->json('data.id');
    ($this->client)($planner)->patchJson("/api/v1/scenarios/{$id}", ['name' => 'X'])->assertApiError(403, 'forbidden')->assertContract();
    ($this->client)($planner)->deleteJson("/api/v1/scenarios/{$id}")->assertApiError(403, 'forbidden')->assertContract();

    // The answers are the forecast, so they take what that takes.
    foreach (['forecast.view', 'accounts.view'] as $missing) {
        $blind = Tenants::member($this->workspace, Tenants::role($this->workspace, "Without {$missing}", array_values(array_diff(
            ['planning.view', 'planning.create', 'planning.update', 'planning.delete', 'forecast.view', 'accounts.view'], [$missing],
        ))));
        ($this->client)($blind)->getJson('/api/v1/scenarios')->assertApiError(403, 'forbidden')->assertContract();
        ($this->client)($blind)->postJson('/api/v1/scenarios/preview', ['adjustments' => [$this->purchase]])->assertApiError(403, 'forbidden')->assertContract();
        ($this->post)([$this->purchase], $blind)->assertApiError(403, 'forbidden')->assertContract();
        // One from before, when the role still had it.
        $id = Tenants::within($this->workspace, fn () => Scenario::query()->create(['user_id' => $blind->id, 'name' => 'Old', 'adjustments' => [$this->purchase]])->id);
        foreach (['', '/forecast'] as $path) {
            ($this->client)($blind)->getJson("/api/v1/scenarios/{$id}{$path}")->assertApiError(403, 'forbidden')->assertContract();
        }
        ($this->client)($blind)->patchJson("/api/v1/scenarios/{$id}", ['name' => 'X'])->assertApiError(403, 'forbidden')->assertContract();
        ($this->client)($blind)->deleteJson("/api/v1/scenarios/{$id}")->assertNoContent();
    }

    Features::disable($this->workspace, 'planning');
    ($this->client)()->getJson('/api/v1/scenarios')->assertApiError(403, 'module_disabled')->assertContract();
});

it('keeps twenty for each member', function () {
    $member = Tenants::member($this->workspace);
    for ($i = 0; $i < 20; $i++) {
        ($this->post)([$this->purchase])->assertCreated();
    }
    ($this->post)([$this->purchase])->assertApiError(409, 'scenario_limit_reached')->assertContract();
    ($this->post)([$this->purchase], $member)->assertCreated();
    ($this->client)()->getJson('/api/v1/scenarios')->assertOk()->assertContract()->assertJsonCount(20, 'data');
});

it('stays in its workspace, also in the database', function () {
    $other = Tenants::workspace($this->workspace->owner);
    Features::enable($other, 'planning');
    $id = ($this->post)([$this->purchase])->assertCreated()->json('data.id');
    $theirs = ($this->client)(workspace: $other)->postJson('/api/v1/scenarios', ['name' => 'There', 'adjustments' => [$this->purchase]])->assertCreated()->json('data.id');
    ($this->client)(workspace: $other)->getJson("/api/v1/scenarios/{$id}")->assertApiError(404, 'not_found');

    RestrictedDatabaseRole::assume();
    expect(DB::table('forecast_scenarios')->count())->toBe(0);
    Tenants::within($this->workspace, function () use ($id, $theirs, $other) {
        $row = (array) DB::table('forecast_scenarios')->sole();
        expect($row['id'])->toBe($id)->and(DB::table('forecast_scenarios')->where('id', $theirs)->delete())->toBe(0)
            ->and(fn () => DB::transaction(fn () => DB::table('forecast_scenarios')->insert([...$row, 'id' => Str::lower((string) Str::ulid()), 'workspace_id' => $other->id])))
            ->toThrow(fn (QueryException $e) => expect($e->getCode())->toBe('42501'));
    });
    ($this->post)([$this->purchase])->assertCreated();
    ($this->client)()->getJson('/api/v1/scenarios?variable=1')->assertOk()->assertJsonCount(2, 'data');
    ($this->client)()->deleteJson("/api/v1/scenarios/{$id}")->assertNoContent();
    expect(Tenants::within($this->workspace, fn () => Scenario::query()->count()))->toBe(1);
});
