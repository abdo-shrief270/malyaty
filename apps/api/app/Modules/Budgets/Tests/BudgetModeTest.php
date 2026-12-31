<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Budgets\Models\Budget;
use App\Modules\Budgets\Models\BudgetModeChange;
use App\Modules\Budgets\Models\EnvelopeAllocation;
use App\Modules\Budgets\Support\SavingsSources;
use App\Modules\Categories\Actions\UpdateCategory;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    goToMonth('2026-12');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($this->workspace, 'budgets');
    $this->account = Accounts::make($this->workspace);
    $this->food = categoryOf($this->workspace);
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
    $this->put = fn (array $data) => ($this->client)()->putJson('/api/v1/workspace/budget-mode', $data);
    $this->targets = ['needs' => 50, 'wants' => 30, 'savings' => 20];
    $this->stored = fn () => Tenants::within($this->workspace, fn () => array_map(fn (string $model) => $model::query()->orderBy('id')->get()->toArray(), [BudgetModeChange::class, Budget::class, EnvelopeAllocation::class]));
});

it('holds from the current month on, and says so in the capabilities', function () {
    ($this->put)(['mode' => 'category_limit'])->assertOk()->assertContract()->assertExactJson(['data' => ['mode' => 'category_limit', 'since' => '2026-12', 'targets' => null]]);
    ($this->client)()->getJson('/api/v1/me/capabilities')->assertOk()->assertJsonPath('workspace.budget_mode', 'category_limit');
    goToMonth('2027-02');
    ($this->put)(['mode' => 'percentage', 'targets' => $this->targets])->assertOk()->assertContract()->assertExactJson(['data' => ['mode' => 'percentage', 'since' => '2027-02', 'targets' => $this->targets]]);
    $modes = fn () => array_map(fn (string $month) => budgetStatus($this, $this->workspace, month: $month)['mode'], ['2026-11', '2026-12', '2027-01', '2027-02', '2027-03']);
    expect($modes())->toBe(['none', 'category_limit', 'category_limit', 'percentage', 'percentage'])
        ->and(logOf($this->workspace, $this->workspace->id)->where('action', 'workspace.updated')->pluck('changes')->all())->toEqual([
            ['budget_mode' => ['old' => 'none', 'new' => 'category_limit']],
            ['budget_mode' => ['old' => 'category_limit', 'new' => 'percentage'], 'budget_targets' => ['old' => ['needs' => 0, 'wants' => 0, 'savings' => 0], 'new' => $this->targets]],
        ]);

    // Other targets hold from this month on too.
    goToMonth('2027-03');
    $other = ['needs' => 70, 'wants' => 30, 'savings' => 0];
    ($this->put)(['mode' => 'percentage', 'targets' => $other])->assertOk()->assertJsonPath('data.since', '2027-02')->assertJsonPath('data.targets', $other);
    $percents = fn (string $month) => array_column(budgetStatus($this, $this->workspace, month: $month)['percentage']['groups'], 'target_percent');
    expect($percents('2027-02'))->toBe([50, 30, 20])->and($percents('2027-03'))->toBe([70, 30, 0]);
});

it('leaves everything as it was after going there and back in one month', function () {
    planBy($this->workspace, 'envelope');
    ($this->client)()->putJson('/api/v1/envelopes', ['envelopes' => [['category_id' => $this->food->id, 'amount' => money(500), 'rollover' => true]]])->assertOk();
    goToMonth('2027-01');
    $before = ($this->stored)();
    $shown = envelopesOf($this, $this->workspace);
    foreach ([['mode' => 'category_limit'], ['mode' => 'none'], ['mode' => 'envelope'], ['mode' => 'envelope']] as $data) {
        ($this->put)($data)->assertOk();
    }
    expect(($this->stored)())->toBe($before)->and(envelopesOf($this, $this->workspace))->toBe($shown)->and($shown['since'])->toBe('2026-12')->and(usageOf($shown['envelopes'][0]))->toBe([0, 500, 0, 500, 0]);

    // After a month in another mode it starts afresh, and the months before are still there.
    ($this->put)(['mode' => 'none']);
    goToMonth('2027-02');
    ($this->put)(['mode' => 'envelope'])->assertJsonPath('data.since', '2027-02');
    expect(envelopesOf($this, $this->workspace)['envelopes'])->toBe([])->and(usageOf(envelopesOf($this, $this->workspace, month: '2026-12')['envelopes'][0]))->toBe([500, 0, 0, 500, 0]);
    ($this->client)()->getJson('/api/v1/envelopes?month=2027-01')->assertApiError(409, 'budget_mode')->assertContract()->assertJsonPath('error.details.mode', 'none');
});

it('refuses bad input', function (array $data, string $field) {
    ($this->put)($data)->assertValidationFailed([$field])->assertContract();
    expect(($this->stored)())->toBe([[], [], []]);
})->with([
    [[], 'mode'], [['mode' => 'weekly'], 'mode'], [['mode' => 'percentage'], 'targets'],
    [['mode' => 'envelope', 'targets' => ['needs' => 50, 'wants' => 30, 'savings' => 20]], 'targets'],
    [['mode' => 'percentage', 'targets' => ['needs' => 50, 'wants' => 30, 'savings' => 21]], 'targets'],
    [['mode' => 'percentage', 'targets' => ['needs' => 100]], 'targets.wants'],
    [['mode' => 'percentage', 'targets' => ['needs' => 49.5, 'wants' => 30.5, 'savings' => 20]], 'targets.needs'],
    [['mode' => 'percentage', 'targets' => ['needs' => -10, 'wants' => 90, 'savings' => 20]], 'targets.needs'],
    [['mode' => 'percentage', 'targets' => ['needs' => 50, 'wants' => 30, 'savings' => 20, 'fun' => 0]], 'targets'],
]);

it('is for those who may manage budgets', function () {
    foreach (['member', 'viewer'] as $role) {
        ($this->client)(Tenants::member($this->workspace, $role))->putJson('/api/v1/workspace/budget-mode', ['mode' => 'envelope'])->assertApiError(403, 'forbidden')->assertContract();
    }
    ($this->client)(Tenants::member($this->workspace, 'admin'))->putJson('/api/v1/workspace/budget-mode', ['mode' => 'envelope'])->assertOk();
});

it('keeps limits, envelopes and targets to their own mode', function () {
    $limit = ['scope_type' => 'category', 'scope_id' => $this->food->id, 'amount' => money(5)];
    planBy($this->workspace, 'category_limit');
    $id = ($this->client)()->postJson('/api/v1/budgets', $limit)->assertCreated()->json('data.id');
    ($this->client)()->putJson('/api/v1/envelopes', ['envelopes' => [['category_id' => $this->food->id, 'amount' => money(5)]]])->assertApiError(409, 'budget_mode')->assertContract();

    planBy($this->workspace, 'envelope');
    foreach ([['post', 'budgets', $limit], ['get', "budgets/{$id}", []], ['patch', "budgets/{$id}", ['rollover' => true]], ['delete', "budgets/{$id}", []], ['put', 'budgets/category-limits', ['limits' => []]]] as [$method, $url, $data]) {
        ($this->client)()->json($method, "/api/v1/{$url}", $data)->assertApiError(409, 'budget_mode')->assertContract()->assertJsonPath('error.details.mode', 'envelope');
    }
    ($this->client)()->getJson('/api/v1/budgets')->assertOk()->assertJsonCount(0, 'data');
    expect(budgetStatus($this, $this->workspace)['budgets'])->toBe([]);
});

it('shares the income out over needs, wants and savings', function () {
    planBy($this->workspace, 'percentage', ['needs' => 50, 'wants' => 30, 'savings' => 20]);
    $group = fn ($category, ?string $group) => Tenants::within($this->workspace, fn () => app(UpdateCategory::class)->handle($category, ['budget_group' => $group]), as: $this->workspace->owner);
    $group($this->food, 'needs');
    [$inside, $treats, $fund] = [categoryOf($this->workspace, 'Market', parent: $this->food), categoryOf($this->workspace, 'Treats', parent: $this->food), categoryOf($this->workspace, 'Fund')];
    $group($treats, 'wants');
    $group($fund, 'savings');
    $spend = fn (int $amount, $category) => Transactions::expense($this->workspace, $this->account, $amount, ['lines' => [['category_id' => $category?->id]]]);
    $spend(1000, $this->food);
    $spend(2000, $inside);
    $spend(3000, $treats);
    $spend(500, $fund);
    $spend(70, null);
    $spend(80, categoryOf($this->workspace, 'Other'));

    $read = function (): array {
        $status = budgetStatus($this, $this->workspace);

        return [array_combine(array_column($status['percentage']['groups'], 'group'), array_map(usageOf(...), $status['percentage']['groups'])), usageOf($status['total']), $status['percentage']];
    };
    [$groups, , $percentage] = $read();
    expect($percentage['has_income'])->toBeFalse()->and($groups['needs'])->toBe([0, 0, 3000, -3000, null]);

    Transactions::income($this->workspace, $this->account, 10001);
    [$groups, $total, $percentage] = $read();
    expect($percentage['has_income'])->toBeTrue()->and($groups)->toBe(['needs' => [5001, 0, 3000, 2001, 59], 'wants' => [3000, 0, 3000, 0, 100], 'savings' => [2000, 0, 500, 1500, 25]])
        ->and($total)->toBe([10001, 0, 6650, 3351, 66])
        ->and(array_map(fn (array $row) => [$row['category']['name'], $row['spent']['amount']], $percentage['groups'][0]['categories']))->toBe([['Market', 2000], ['Food', 1000]])
        ->and($percentage['groups'][1]['thresholds_passed'])->toBe([80, 100])
        ->and([$percentage['without_group']['spent'], array_map(fn (array $row) => $row['category']['name'] ?? null, $percentage['without_group']['categories'])])->toBe([money(150), ['Other', null]]);

    // What another module says was put aside counts as savings, at the rate of its day.
    Rates::feed('2026-12-05', ['EGP' => '50']);
    app(SavingsSources::class)->register('budgets', 'goals.view', fn (string $from, string $to) => $from === '2026-12-01' && $to === '2026-12-31'
        ? [[Money::of(100, 'EGP'), '2026-12-01'], [Money::of(10, 'USD'), '2026-12-05'], [Money::of(7, 'SAR'), '2026-12-05'], [Money::of(9, 'USD'), '2026-12-01']] : []);
    [$groups, $total, $percentage] = $read();
    expect($groups['savings'])->toBe([2000, 0, 1100, 900, 55])->and($total)->toBe([10001, 0, 7250, 2751, 72])
        ->and([$percentage['groups'][2]['spending'], $percentage['groups'][2]['set_aside'], $percentage['groups'][0]['set_aside'], $percentage['unconverted_currencies']])->toBe([money(500), money(600), money(0), ['SAR', 'USD']]);
});

it('shares out the income as each member sees it', function () {
    planBy($this->workspace, 'percentage', $this->targets);
    Tenants::within($this->workspace, fn () => app(UpdateCategory::class)->handle($this->food, ['budget_group' => 'needs']), as: $this->workspace->owner);
    $line = ['lines' => [['category_id' => $this->food->id]]];
    Transactions::income($this->workspace, $this->account, 1000);
    Transactions::expense($this->workspace, $this->account, 100, $line);
    [$one, $two] = [Tenants::member($this->workspace), Tenants::member($this->workspace)];
    foreach ([[$one, 200, 20], [$two, 40, 3]] as [$member, $received, $spent]) {
        $private = Accounts::make($this->workspace, ['visibility' => 'private'], as: $member);
        Transactions::income($this->workspace, $private, $received, as: $member);
        Transactions::expense($this->workspace, $private, $spent, $line, $member);
    }
    foreach ([[$this->workspace->owner, 1000, 100], [$one, 1200, 120], [$two, 1040, 103]] as [$user, $income, $spent]) {
        $status = budgetStatus($this, $this->workspace, $user);
        $needs = $status['percentage']['groups'][0];
        expect([$status['income'], $needs['amount'], $needs['spent'], $needs['categories'][0]['spent'], $status['total']['spent']])
            ->toBe([money($income), money(intdiv($income, 2)), money($spent), money($spent), money($spent)]);
    }
});

it('changes nothing in another workspace', function () {
    $theirs = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($theirs, 'budgets');
    planBy($theirs, 'category_limit');
    goToMonth('2027-01');
    planBy($theirs, 'percentage', ['needs' => 10, 'wants' => 20, 'savings' => 70]);
    $read = fn () => [
        array_map(fn (string $month) => budgetStatus($this, $theirs, month: $month), ['2026-12', '2027-01']),
        Tenants::within($theirs, fn () => array_map(fn (string $model) => $model::query()->orderBy('id')->get()->toArray(), [BudgetModeChange::class, Budget::class])),
        Tenants::as($this, $theirs->owner, $theirs)->getJson('/api/v1/me/capabilities')->assertOk()->json('workspace.budget_mode'),
    ];
    $before = $read();
    foreach ([['mode' => 'percentage', 'targets' => $this->targets], ['mode' => 'envelope'], ['mode' => 'none']] as $data) {
        ($this->put)($data)->assertOk();
    }
    expect($read())->toBe($before)->and($before[2])->toBe('percentage')->and(array_column($before[0], 'mode'))->toBe(['category_limit', 'percentage']);
});
