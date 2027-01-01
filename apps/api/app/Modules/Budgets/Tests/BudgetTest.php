<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Budgets\Models\Budget;
use App\Modules\Budgets\Models\BudgetAmount;
use App\Modules\Categories\Actions\EnsureSystemCategory;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/../../Projects/Tests/Helpers.php';
require_once __DIR__.'/../../Reports/Tests/Helpers.php';

beforeEach(function () {
    goToMonth('2026-12');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($this->workspace, 'budgets', 'projects');
    $this->account = Accounts::make($this->workspace);
    $this->food = categoryOf($this->workspace);
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
    planBy($this->workspace, 'category_limit');
    $this->limit = fn (array $data = []) => ($this->client)()->postJson('/api/v1/budgets', ['scope_type' => 'category', 'scope_id' => $this->food->id, 'amount' => money(10000), ...$data]);
    $this->spend = fn (int $amount, ?string $on = null, $category = null, array $line = []) => Transactions::expense($this->workspace, $this->account, $amount, ['occurred_on' => $on ?? now()->toDateString(), 'lines' => [['category_id' => ($category ?? $this->food)->id, ...$line]]]);
});

it('sets, shows, changes and takes away a limit', function () {
    $created = ($this->limit)(['scope_id' => strtoupper($this->food->id), 'alert_thresholds' => [100, 50]])->assertCreated()->assertContract();
    $id = $created->json('data.id');
    expect($created->json('data'))->toBe([
        'id' => $id, 'scope_type' => 'category', 'scope_id' => $this->food->id,
        'category' => ['id' => $this->food->id, 'name' => 'Food', 'icon' => $this->food->icon, 'color' => $this->food->color, 'is_archived' => false, 'parent_id' => null],
        'period' => 'monthly', 'amount' => money(10000), 'rollover' => false, 'alert_thresholds' => [50, 100], 'starts_on' => '2026-12-01', 'ends_on' => null, 'can' => ['update' => true, 'delete' => true],
    ]);
    ($this->client)()->getJson("/api/v1/budgets/{$id}")->assertOk()->assertContract()->assertJsonPath('data', $created->json('data'));
    ($this->client)()->getJson('/api/v1/budgets')->assertOk()->assertContract()->assertJsonPath('data', [$created->json('data')]);

    ($this->client)()->patchJson("/api/v1/budgets/{$id}", ['amount' => money(12000), 'rollover' => true, 'alert_thresholds' => []])->assertOk()->assertContract()
        ->assertJsonPath('data.amount', money(12000))->assertJsonPath('data.rollover', true)->assertJsonPath('data.alert_thresholds', []);
    // Nothing new is no change.
    ($this->client)()->patchJson("/api/v1/budgets/{$id}", ['amount' => money(12000), 'rollover' => true])->assertOk();
    $log = logOf($this->workspace, $id);
    expect($log->pluck('action')->all())->toBe(['budget.created', 'budget.updated'])->and($log[1]->changes['amount'])->toEqual(['old' => 10000, 'new' => 12000]);

    // It began this month, so nothing is left of it.
    ($this->client)()->deleteJson("/api/v1/budgets/{$id}")->assertNoContent()->assertContract();
    foreach (['getJson', 'patchJson', 'deleteJson'] as $method) {
        ($this->client)()->{$method}("/api/v1/budgets/{$id}")->assertApiError(404, 'not_found')->assertContract();
    }
    expect(Tenants::within($this->workspace, fn () => [Budget::query()->count(), BudgetAmount::query()->count()]))->toBe([0, 0]);
});

it('refuses bad input', function (array $data, string $field) {
    ($this->limit)($data)->assertValidationFailed([$field])->assertContract();
    expect(Tenants::within($this->workspace, fn () => Budget::query()->count()))->toBe(0);
})->with([
    'no scope' => [['scope_id' => null], 'scope_id'],
    'a scope of another kind' => [['scope_type' => 'budget_group'], 'scope_type'],
    'a category that is not there' => [['scope_id' => '01j00000000000000000000000'], 'scope_id'],
    'a project that is not there' => [['scope_type' => 'project'], 'scope_id'],
    'a cost center without its module' => [['scope_type' => 'cost_center'], 'scope_id'],
    'nothing' => [['amount' => ['amount' => 0, 'currency' => 'EGP']], 'amount'],
    'decimals' => [['amount' => ['amount' => 1.5, 'currency' => 'EGP']], 'amount'],
    'too much' => [['amount' => ['amount' => 1000000000000000, 'currency' => 'EGP']], 'amount.amount'],
    'another currency' => [['amount' => ['amount' => 5, 'currency' => 'USD']], 'amount'],
    'a category for some days' => [['period' => 'total', 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-05'], 'period'],
    'days for every month' => [['starts_on' => '2026-12-01'], 'starts_on'],
    'an alert above 200%' => [['alert_thresholds' => [201]], 'alert_thresholds.0'],
    'an alert twice' => [['alert_thresholds' => [50, 50]], 'alert_thresholds.0'],
    'six alerts' => [['alert_thresholds' => [1, 2, 3, 4, 5, 6]], 'alert_thresholds'],
    'an alert in words' => [['alert_thresholds' => ['50']], 'alert_thresholds.0'],
]);

it('takes only a category for expenses that is not archived', function () {
    ($this->limit)(['scope_id' => categoryOf($this->workspace, 'Salary', 'income')->id])->assertValidationFailed(['scope_id']);
    ($this->client)()->patchJson("/api/v1/categories/{$this->food->id}", ['is_archived' => true])->assertOk();
    ($this->limit)()->assertValidationFailed(['scope_id']);
});

it('has one running budget for each scope, and keeps its scope and period', function () {
    $id = ($this->limit)()->assertCreated()->json('data.id');
    ($this->limit)()->assertApiError(409, 'budget_exists')->assertContract();
    // Also one of its sub-category: that is another scope.
    ($this->limit)(['scope_id' => categoryOf($this->workspace, 'Restaurants', parent: $this->food)->id])->assertCreated();
    ($this->client)()->patchJson("/api/v1/budgets/{$id}", ['scope_id' => $this->food->id])->assertValidationFailed(['scope_id']);
    ($this->client)()->patchJson("/api/v1/budgets/{$id}", ['period' => 'monthly'])->assertValidationFailed(['period']);
    ($this->client)()->patchJson("/api/v1/budgets/{$id}", ['ends_on' => '2027-01-01'])->assertValidationFailed(['ends_on']);
});

it('keeps the amounts of the months before', function () {
    ($this->spend)(9000);
    $id = ($this->limit)()->json('data.id');
    goToMonth('2027-02');
    ($this->client)()->patchJson("/api/v1/budgets/{$id}", ['amount' => money(5000)])->assertOk()->assertJsonPath('data.amount', money(5000));
    ($this->spend)(2000);

    $of = fn (string $month) => usageOf(budgetStatus($this, $this->workspace, month: $month)['budgets'][0]);
    expect($of('2026-12'))->toBe([10000, 0, 9000, 1000, 90])->and($of('2027-01'))->toBe([10000, 0, 0, 10000, 0])->and($of('2027-02'))->toBe([5000, 0, 2000, 3000, 40])
        ->and(budgetStatus($this, $this->workspace, month: '2026-11')['budgets'])->toBe([]);

    // Taking it away ends it with last month.
    ($this->client)()->deleteJson("/api/v1/budgets/{$id}")->assertNoContent();
    expect($of('2027-01'))->toBe([10000, 0, 0, 10000, 0])->and(budgetStatus($this, $this->workspace, month: '2027-02')['budgets'])->toBe([]);
    ($this->client)()->getJson("/api/v1/budgets/{$id}")->assertApiError(404, 'not_found');
    ($this->limit)(['amount' => money(1)])->assertCreated();
    expect($of('2027-01'))->toBe([10000, 0, 0, 10000, 0])->and($of('2027-02'))->toBe([1, 0, 2000, -1999, 200000]);
});

it('moves on what is left, and what was spent too much, when it rolls over', function () {
    $id = ($this->limit)(['rollover' => true])->json('data.id');
    ($this->spend)(4000);
    ($this->spend)(20000, '2026-12-01');
    goToMonth('2027-01');
    ($this->spend)(1000);
    goToMonth('2027-02');
    $of = fn (string $month) => usageOf(budgetStatus($this, $this->workspace, month: $month)['budgets'][0]);
    expect($of('2026-12'))->toBe([10000, 0, 24000, -14000, 240])
        // There is less than nothing to spend, so it is no part of anything.
        ->and($of('2027-01'))->toBe([10000, -14000, 1000, -5000, null])
        ->and($of('2027-02'))->toBe([10000, -5000, 0, 5000, 0]);
    ($this->client)()->patchJson("/api/v1/budgets/{$id}", ['rollover' => false])->assertOk();
    expect($of('2027-02'))->toBe([10000, 0, 0, 10000, 0]);
});

it('counts sub-categories, and adds no limit up twice', function () {
    $inside = categoryOf($this->workspace, 'Restaurants', parent: $this->food);
    $rent = categoryOf($this->workspace, 'Rent');
    ($this->limit)();
    ($this->limit)(['scope_id' => $inside->id, 'amount' => money(3000)]);
    ($this->limit)(['scope_id' => $rent->id, 'amount' => money(50000)]);
    ($this->spend)(1000);
    ($this->spend)(2500, category: $inside);
    ($this->spend)(5000, category: categoryOf($this->workspace, 'Travel'));
    Transactions::income($this->workspace, $this->account, 90000);

    $status = budgetStatus($this, $this->workspace);
    $byName = usagesByName($status['budgets']);
    ksort($byName);
    expect($byName)->toBe(['Food' => [10000, 0, 3500, 6500, 35], 'Rent' => [50000, 0, 0, 50000, 0], 'Restaurants' => [3000, 0, 2500, 500, 83]])
        ->and(array_column($status['budgets'], 'thresholds_passed', null))->toContain([80])
        ->and(usageOf($status['total']))->toBe([60000, 0, 3500, 56500, 5])
        ->and([$status['mode'], $status['income'], $status['expense'], $status['days_left'], $status['per_day']])->toBe(['category_limit', money(90000), money(8500), 12, money(4708)])
        ->and($status['percentage'])->toBeNull();
    // Another month has no days left, and nothing to spend on them.
    $before = budgetStatus($this, $this->workspace, month: '2026-11');
    expect([$before['mode'], $before['days_left'], $before['per_day'], $before['total']])->toBe(['none', null, null, null]);
    ($this->spend)(90000);
    expect(budgetStatus($this, $this->workspace)['per_day'])->toBe(money(0));
});

it('counts for projects and cost centers in every mode', function () {
    $project = projectOf($this->workspace);
    Features::enable($this->workspace, 'cost_centers');
    $center = carOf($this->workspace)->id;
    planBy($this->workspace, 'none');
    $create = fn (array $data) => ($this->client)()->postJson('/api/v1/budgets', $data);
    $monthly = $create(['scope_type' => 'project', 'scope_id' => $project->id, 'amount' => money(1000), 'rollover' => true])->assertCreated()->assertContract();
    expect($monthly->json('data.category'))->toBeNull();
    $total = ['scope_type' => 'cost_center', 'scope_id' => $center, 'period' => 'total', 'amount' => money(9000), 'starts_on' => '2026-12-10', 'ends_on' => '2027-02-10'];
    $create([...$total, 'ends_on' => '2026-12-09'])->assertValidationFailed(['ends_on']);
    $create([...$total, 'rollover' => true])->assertValidationFailed(['rollover']);
    $create(['ends_on' => null, ...array_diff_key($total, ['ends_on' => 1])])->assertValidationFailed(['ends_on']);
    $id = $create($total)->assertCreated()->assertContract()->assertJsonPath('data.starts_on', '2026-12-10')->json('data.id');
    // Any day in common is too many.
    $create([...$total, 'starts_on' => '2027-02-10', 'ends_on' => '2027-03-01'])->assertApiError(409, 'budget_exists');
    $create([...$total, 'starts_on' => '2027-02-11', 'ends_on' => '2027-03-01'])->assertCreated();
    ($this->client)()->patchJson("/api/v1/budgets/{$id}", ['ends_on' => '2027-02-11'])->assertApiError(409, 'budget_exists')->assertContract();

    ($this->spend)(700, line: ['project_id' => $project->id]);
    ($this->spend)(1, '2026-12-09', line: ['cost_center_id' => $center]);
    ($this->spend)(20, '2026-12-10', line: ['cost_center_id' => $center]);
    goToMonth('2027-01');
    ($this->spend)(300, line: ['cost_center_id' => $center, 'project_id' => $project->id]);
    foreach (['none', 'envelope', 'percentage', 'category_limit'] as $mode) {
        planBy($this->workspace, $mode, $mode === 'percentage' ? ['needs' => 50, 'wants' => 30, 'savings' => 20] : null);
        $rows = array_column(budgetStatus($this, $this->workspace)['budgets'], null, null);
        $usages = array_combine(array_map(fn (array $row) => $row['budget']['scope_type'], $rows), array_map(usageOf(...), $rows));
        expect($usages)->toEqual(['project' => [1000, 300, 300, 1000, 23], 'cost_center' => [9000, 0, 320, 8680, 3]]);
    }
});

it('has one amount for all days of a total, also when it begins earlier', function () {
    $total = ['scope_type' => 'project', 'scope_id' => projectOf($this->workspace)->id, 'period' => 'total', 'starts_on' => '2027-03-01', 'ends_on' => '2027-06-30'];
    $id = ($this->limit)([...$total, 'amount' => money(1000)])->assertCreated()->json('data.id');
    ($this->client)()->patchJson("/api/v1/budgets/{$id}", ['starts_on' => '2027-01-10', 'amount' => money(2000)])->assertOk()->assertJsonPath('data.amount', money(2000));
    goToMonth('2027-04');
    ($this->client)()->getJson("/api/v1/budgets/{$id}")->assertOk()->assertJsonPath('data.amount', money(2000));
    expect(budgetStatus($this, $this->workspace)['budgets'][0]['amount'])->toBe(money(2000));
});

it('leaves the days of a budget that was taken away to a new one', function () {
    $total = ['scope_type' => 'project', 'scope_id' => projectOf($this->workspace)->id, 'period' => 'total', 'starts_on' => '2026-12-01', 'ends_on' => '2027-06-30'];
    $id = ($this->limit)($total)->assertCreated()->json('data.id');
    goToMonth('2027-01');
    ($this->client)()->deleteJson("/api/v1/budgets/{$id}")->assertNoContent();
    ($this->limit)($total)->assertCreated();
    ($this->limit)($total)->assertApiError(409, 'budget_exists');
});

it('shows each member their own numbers of a project, and keeps a project that was planned for', function () {
    $project = projectOf($this->workspace);
    $id = ($this->limit)(['scope_type' => 'project', 'scope_id' => $project->id, 'amount' => money(1000)])->assertCreated()->json('data.id');
    [$one, $two] = [Tenants::member($this->workspace), Tenants::member($this->workspace)];
    $line = ['lines' => [['category_id' => $this->food->id, 'project_id' => $project->id]]];
    ($this->spend)(100, line: ['project_id' => $project->id]);
    foreach ([[$one, 20], [$two, 3]] as [$member, $amount]) {
        Transactions::expense($this->workspace, Accounts::make($this->workspace, ['visibility' => 'private'], as: $member), $amount, $line, $member);
    }
    foreach ([[$this->workspace->owner, 100], [$one, 120], [$two, 103]] as [$user, $spent]) {
        expect(budgetStatus($this, $this->workspace, $user)['budgets'][0]['spent'])->toBe(money($spent))
            ->and(widgetFor($this, $this->workspace, $user, 'budgets')['rows'][0]['spent'])->toBe(money($spent));
    }

    $empty = projectOf($this->workspace);
    $budget = ($this->limit)(['scope_type' => 'project', 'scope_id' => $empty->id])->assertCreated()->json('data.id');
    $delete = fn () => ($this->client)()->deleteJson("/api/v1/projects/{$empty->id}");
    $delete()->assertApiError(409, 'project_in_use')->assertContract();
    ($this->client)()->deleteJson("/api/v1/budgets/{$budget}")->assertNoContent();
    $delete()->assertNoContent();
});

it('saves all limits at once, and the same again changes nothing', function () {
    [$rent, $fun, $old] = [categoryOf($this->workspace, 'Rent'), categoryOf($this->workspace, 'Fun'), categoryOf($this->workspace, 'Old')];
    ($this->limit)();
    ($this->limit)(['scope_id' => $old->id]);
    goToMonth('2027-01');
    ($this->limit)(['scope_id' => $fun->id]);
    $put = fn (array $limits) => ($this->client)()->putJson('/api/v1/budgets/category-limits', ['limits' => $limits]);
    $limits = [['category_id' => $rent->id, 'amount' => money(70000), 'rollover' => true, 'alert_thresholds' => [90]], ['category_id' => $this->food->id, 'amount' => money(8000)]];
    $saved = $put($limits)->assertOk()->assertContract()->assertJsonPath('data.month', '2027-01');
    $sorted = usagesByName($saved->json('data.budgets'));
    ksort($sorted);
    expect($sorted)->toBe(['Food' => [8000, 0, 0, 8000, 0], 'Rent' => [70000, 0, 0, 70000, 0]]);
    $stored = fn () => Tenants::within($this->workspace, fn () => [Budget::query()->orderBy('id')->get()->toJson(), BudgetAmount::query()->orderBy('id')->get()->toJson()]);
    $before = $stored();
    $put($limits)->assertOk();
    expect($stored())->toBe($before)
        // The one that was not in the list keeps its past, and the one that had none is gone.
        ->and(array_keys(usagesByName(budgetStatus($this, $this->workspace, month: '2026-12')['budgets'])))->toEqualCanonicalizing(['Food', 'Old'])
        ->and(usagesByName(budgetStatus($this, $this->workspace, month: '2026-12')['budgets'])['Food'][0])->toBe(10000);

    // All or nothing.
    $put([['category_id' => $rent->id, 'amount' => money(1)], ['category_id' => '01j00000000000000000000000', 'amount' => money(1)]])->assertValidationFailed(['limits.1.category_id'])->assertContract();
    $put([['category_id' => $rent->id, 'amount' => money(1)], ['category_id' => strtoupper($rent->id), 'amount' => money(1)]])->assertValidationFailed(['limits.0.category_id']);
    $put([['category_id' => $rent->id, 'amount' => money(1, 'USD')]])->assertValidationFailed(['limits.0.amount']);
    $put([['category_id' => $rent->id, 'amount' => money(1), 'alert_thresholds' => [0]]])->assertValidationFailed(['limits.0.alert_thresholds.0']);
    $put([['category_id' => $rent->id, 'amount' => money(1), 'alert_thresholds' => [80, 80]]])->assertValidationFailed(['limits.0.alert_thresholds'])->assertContract();
    ($this->client)()->putJson('/api/v1/budgets/category-limits')->assertValidationFailed(['limits']);
    expect($stored())->toBe($before);
    // One that is archived later can stay.
    ($this->client)()->patchJson("/api/v1/categories/{$rent->id}", ['is_archived' => true])->assertOk();
    $put($limits)->assertOk();
    // Two limits may have the same alerts.
    $put(array_map(fn (array $limit) => [...$limit, 'alert_thresholds' => [80, 100]], $limits))->assertOk();
    $put([])->assertOk()->assertJsonPath('data.budgets', []);
});

it('lets members do what their role allows, and reach what they made', function () {
    $member = Tenants::member($this->workspace);
    $editor = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Planner', ['budgets.view', 'budgets.create', 'budgets.update', 'budgets.delete']));
    $viewer = Tenants::member($this->workspace, Role::VIEWER);
    $id = ($this->limit)()->json('data.id');
    $scope = ['scope_type' => 'category', 'scope_id' => categoryOf($this->workspace, 'Rent')->id, 'amount' => money(5)];

    ($this->client)($viewer)->getJson("/api/v1/budgets/{$id}")->assertOk()->assertJsonPath('data.can', ['update' => false, 'delete' => false]);
    ($this->client)($viewer)->postJson('/api/v1/budgets', $scope)->assertApiError(403, 'forbidden')->assertContract();
    foreach ([$viewer, $editor] as $user) {
        ($this->client)($user)->patchJson("/api/v1/budgets/{$id}", ['rollover' => true])->assertApiError(403, 'forbidden');
        ($this->client)($user)->deleteJson("/api/v1/budgets/{$id}")->assertApiError(403, 'forbidden');
        ($this->client)($user)->putJson('/api/v1/budgets/category-limits', ['limits' => []])->assertApiError(403, 'forbidden')->assertContract();
    }
    $own = ($this->client)($editor)->postJson('/api/v1/budgets', $scope)->assertCreated()->assertJsonPath('data.can', ['update' => true, 'delete' => true])->json('data.id');
    ($this->client)($editor)->patchJson("/api/v1/budgets/{$own}", ['rollover' => true])->assertOk();
    ($this->client)()->deleteJson("/api/v1/budgets/{$own}")->assertNoContent();

    $none = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Nothing', ['accounts.view']));
    foreach (['budgets', "budgets/{$id}", 'budgets/status'] as $url) {
        ($this->client)($none)->getJson("/api/v1/{$url}")->assertApiError(403, 'forbidden')->assertContract();
        ($this->client)($member)->getJson("/api/v1/{$url}")->assertOk();
    }
});

it('is closed to other workspaces, and while it is switched off', function () {
    $id = ($this->limit)()->json('data.id');
    $other = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    Features::enable($other, 'budgets');
    planBy($other, 'category_limit');
    $client = fn () => Tenants::as($this, $other->owner, $other);
    $client()->getJson('/api/v1/budgets')->assertOk()->assertJsonCount(0, 'data');
    $client()->getJson("/api/v1/budgets/{$id}")->assertApiError(404, 'not_found');
    $client()->patchJson("/api/v1/budgets/{$id}", ['rollover' => true])->assertApiError(404, 'not_found');
    $client()->deleteJson("/api/v1/budgets/{$id}")->assertApiError(404, 'not_found');
    $client()->postJson('/api/v1/budgets', ['scope_type' => 'category', 'scope_id' => $this->food->id, 'amount' => money(5)])->assertValidationFailed(['scope_id']);
    $client()->putJson('/api/v1/budgets/category-limits', ['limits' => [['category_id' => $this->food->id, 'amount' => money(5)]]])->assertValidationFailed(['limits.0.category_id']);
    Tenants::as($this, $other->owner, $this->workspace)->getJson('/api/v1/budgets/status')->assertApiError(403, 'workspace_forbidden');

    Features::disable($this->workspace, 'budgets');
    ($this->client)()->getJson('/api/v1/budgets')->assertApiError(403, 'module_disabled')->assertContract();
    ($this->client)()->putJson('/api/v1/workspace/budget-mode', ['mode' => 'none'])->assertApiError(403, 'module_disabled')->assertContract();
});

it('keeps a category that was planned for, also after the budget ended', function () {
    $delete = fn ($category) => ($this->client)()->deleteJson("/api/v1/categories/{$category->id}");
    $id = ($this->limit)()->json('data.id');
    $delete($this->food)->assertApiError(409, 'category_in_use');
    goToMonth('2027-01');
    ($this->client)()->deleteJson("/api/v1/budgets/{$id}")->assertNoContent();
    $delete($this->food)->assertApiError(409, 'category_in_use');
    $delete(categoryOf($this->workspace, 'Rent'))->assertNoContent();
});

it('shows a month that is one, at most a year ahead', function (string $month, bool $isRight) {
    $answer = ($this->client)()->getJson("/api/v1/budgets/status?month={$month}");
    $isRight ? $answer->assertOk()->assertJsonPath('data.month', $month) : $answer->assertValidationFailed(['month'])->assertContract();
})->with([['2027-12', true], ['2028-01', false], ['2026-13', false], ['2026-1', false], ['1999-12', false], ['2000-01', true], ['next', false]]);

it('plans nothing for money that only changes hands', function () {
    $workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    Features::enable($workspace, 'budgets', 'people_ledger');
    $lent = Tenants::within($workspace, fn () => app(EnsureSystemCategory::class)->handle('loan_lent'), as: $workspace->owner);
    $as = fn () => Tenants::as($this, $workspace->owner, $workspace);
    $refused = 'Money lent or paid back does not count as spending. Choose another category.';

    planBy($workspace, 'category_limit');
    $as()->postJson('/api/v1/budgets', ['scope_type' => 'category', 'scope_id' => $lent->id, 'amount' => money(1000)])
        ->assertUnprocessable()->assertContract()->assertJsonPath('error.details.fields.scope_id.0', $refused);
    $as()->putJson('/api/v1/budgets/category-limits', ['limits' => [['category_id' => $lent->id, 'amount' => money(1000)]]])
        ->assertUnprocessable()->assertContract();
    planBy($workspace, 'envelope');
    $as()->putJson('/api/v1/envelopes', ['envelopes' => [['category_id' => $lent->id, 'amount' => money(1000)]]])
        ->assertUnprocessable()->assertContract();
});
