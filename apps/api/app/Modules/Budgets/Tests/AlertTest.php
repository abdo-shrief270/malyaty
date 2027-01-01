<?php

use App\Modules\Accounts\Actions\UpdateAccount;
use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Budgets\Events\BudgetThresholdReached;
use App\Modules\Budgets\Jobs\CheckBudgets;
use App\Modules\Budgets\Models\BudgetAlert;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Actions\VoidTransaction;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/../../Projects/Tests/Helpers.php';

// The queue runs a job at once here.
beforeEach(function () {
    goToMonth('2026-12');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($this->workspace, 'budgets', 'projects');
    $this->account = Accounts::make($this->workspace);
    $this->food = categoryOf($this->workspace);
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
    planBy($this->workspace, 'category_limit');
    $this->limit = fn (array $data = []) => ($this->client)()->postJson('/api/v1/budgets', ['scope_type' => 'category', 'scope_id' => $this->food->id, 'amount' => money(1000), ...$data])->assertCreated()->json('data.id');
    $this->spend = fn (int $amount, array $data = [], $as = null, $account = null) => Transactions::expense($this->workspace, $account ?? $this->account, $amount, ['lines' => [['category_id' => $this->food->id]], ...$data], $as);
    $this->raised = [];
    Event::listen(BudgetThresholdReached::class, function (BudgetThresholdReached $event) {
        $this->raised[] = [$event->subjectType, $event->subjectKey, $event->month, $event->threshold, $event->forUserId];
    });
});

it('tells once for each threshold, month and budget', function () {
    $id = ($this->limit)();
    ($this->spend)(799);
    expect($this->raised)->toBe([]);
    $last = ($this->spend)(1);
    expect($this->raised)->toBe([['budget', $id, '2026-12', 80, null]]);
    // It falls and rises again.
    Tenants::within($this->workspace, fn () => app(VoidTransaction::class)->handle($last, 'Twice'), as: $this->workspace->owner);
    ($this->spend)(100);
    expect($this->raised)->toHaveCount(1);
    // Income counts for nothing here, and neither does what is not posted.
    ($this->spend)(9000, ['status' => 'draft']);
    ($this->spend)(9000, ['status' => 'pending']);
    expect($this->raised)->toHaveCount(1);
    ($this->spend)(9000);
    expect($this->raised[1])->toBe(['budget', $id, '2026-12', 100, null]);
    // An earlier month is told for itself, and before the first one there is no budget.
    ($this->spend)(9000, ['occurred_on' => '2026-11-30']);
    expect($this->raised)->toHaveCount(2);
    goToMonth('2027-01');
    ($this->spend)(850);
    expect(array_slice($this->raised, 2))->toBe([['budget', $id, '2027-01', 80, null]]);
});

it('tells nothing about old months when the amount changes', function () {
    $id = ($this->limit)();
    ($this->spend)(700);
    ($this->client)()->patchJson("/api/v1/budgets/{$id}", ['amount' => money(500)])->assertOk();
    expect($this->raised)->toBe([]);
    goToMonth('2027-01');
    ($this->spend)(1);
    expect($this->raised)->toBe([]);
});

it('tells the parent and the sub-category, and the month a budget moves on into', function () {
    $inside = categoryOf($this->workspace, 'Restaurants', parent: $this->food);
    $food = ($this->limit)(['rollover' => true]);
    $own = ($this->limit)(['scope_id' => $inside->id, 'amount' => money(100), 'alert_thresholds' => [50]]);
    $other = ($this->limit)(['scope_id' => categoryOf($this->workspace, 'Rent')->id]);
    ($this->spend)(60, ['lines' => [['category_id' => $inside->id]]]);
    expect($this->raised)->toBe([['budget', $own, '2026-12', 50, null]]);
    goToMonth('2027-01');
    ($this->spend)(850);
    $this->raised = [];
    // In December there is 1000 to spend and nothing gets to 80%, but January has 940 + 1000 - 850 without this.
    ($this->spend)(700, ['occurred_on' => '2026-12-31']);
    expect($this->raised)->toBe([]);
    ($this->spend)(300, ['occurred_on' => '2026-12-31']);
    expect($this->raised)->toEqualCanonicalizing([['budget', $food, '2026-12', 80, null], ['budget', $food, '2026-12', 100, null], ['budget', $food, '2027-01', 80, null]])
        ->and(array_column($this->raised, 1))->not->toContain($other);
});

it('keeps private spending to its owner', function () {
    $id = ($this->limit)();
    $member = Tenants::member($this->workspace);
    $mine = Accounts::make($this->workspace, ['visibility' => 'private'], as: $member);
    ($this->spend)(500);
    ($this->spend)(350, account: $mine, as: $member);
    expect($this->raised)->toBe([['budget', $id, '2026-12', 80, $member->id]]);
    // Now shared spending alone gets there too: the others are told, and the member is not told again.
    ($this->spend)(300);
    expect(array_slice($this->raised, 1))->toBe([['budget', $id, '2026-12', 80, null], ['budget', $id, '2026-12', 100, $member->id]]);
    ($this->spend)(300);
    ($this->spend)(300, account: $mine, as: $member);
    expect(array_slice($this->raised, 3))->toBe([['budget', $id, '2026-12', 100, null]]);

    // Somebody who left sees nothing any more, and nobody hears of it.
    goToMonth('2027-01');
    ($this->spend)(900, account: $mine, as: $member);
    $this->raised = [];
    ($this->client)()->deleteJson('/api/v1/members/'.Tenants::within($this->workspace, fn () => WorkspaceMember::query()->where('user_id', $member->id)->value('id')))->assertSuccessful();
    goToMonth('2027-02');
    ($this->spend)(1);
    expect($this->raised)->toBe([]);
});

it('tells about envelopes and groups', function () {
    planBy($this->workspace, 'envelope');
    ($this->spend)(10);
    expect($this->raised)->toBe([]);
    ($this->client)()->putJson('/api/v1/envelopes', ['envelopes' => [['category_id' => $this->food->id, 'amount' => money(100), 'rollover' => true]]])->assertOk();
    ($this->spend)(75);
    expect($this->raised)->toBe([['envelope', $this->food->id, '2026-12', 80, null]]);

    planBy($this->workspace, 'percentage', ['needs' => 60, 'wants' => 40, 'savings' => 0]);
    ($this->client)()->patchJson("/api/v1/categories/{$this->food->id}", ['budget_group' => 'needs'])->assertOk();
    $this->raised = [];
    // Without income there is no target.
    ($this->spend)(5);
    expect($this->raised)->toBe([]);
    Transactions::income($this->workspace, $this->account, 200);
    ($this->spend)(10);
    expect($this->raised)->toBe([['budget_group', 'needs', '2026-12', 80, null]]);
});

it('tells about projects and cost centers in every mode, once for all days of a total', function () {
    planBy($this->workspace, 'none');
    $project = projectOf($this->workspace);
    $monthly = ($this->limit)(['scope_type' => 'project', 'scope_id' => $project->id, 'amount' => money(100), 'alert_thresholds' => [100]]);
    Features::enable($this->workspace, 'cost_centers');
    $center = carOf($this->workspace)->id;
    $total = ($this->limit)(['scope_type' => 'cost_center', 'scope_id' => $center, 'period' => 'total', 'starts_on' => '2026-12-05', 'ends_on' => '2027-02-10', 'amount' => money(100), 'alert_thresholds' => [100]]);
    $line = [['category_id' => $this->food->id, 'project_id' => $project->id, 'cost_center_id' => $center]];
    ($this->spend)(60, ['lines' => $line, 'occurred_on' => '2026-12-10']);
    goToMonth('2027-01');
    ($this->spend)(70, ['lines' => $line]);
    expect($this->raised)->toBe([['budget', $total, null, 100, null]]);
    ($this->spend)(70, ['lines' => $line]);
    expect(array_slice($this->raised, 1))->toBe([['budget', $monthly, '2027-01', 100, null]]);
});

it('looks once for many lines, and only when there may be something', function () {
    ($this->limit)();
    Queue::fake();
    $rent = categoryOf($this->workspace, 'Rent');
    ($this->spend)(5, ['lines' => [['category_id' => $this->food->id, 'amount' => Money::of(2, 'EGP')], ['category_id' => $rent->id, 'amount' => Money::of(3, 'EGP')]]]);
    foreach (range(1, 5) as $n) {
        ($this->spend)($n);
    }
    Queue::assertPushed(CheckBudgets::class, 2);
    ($this->spend)(5, ['occurred_on' => '2026-11-11']);
    Queue::assertPushed(CheckBudgets::class, 3);
    Transactions::income($this->workspace, $this->account, 5);
    ($this->spend)(5, ['lines' => [['category_id' => null]]]);
    planBy($this->workspace, 'none');
    ($this->spend)(5, ['occurred_on' => '2026-10-11']);
    planBy($this->workspace, 'category_limit');
    Features::disable($this->workspace, 'budgets');
    ($this->spend)(5, ['occurred_on' => '2026-10-11']);
    Queue::assertPushed(CheckBudgets::class, 3);
});

it('tells everybody once an account is shared, and forgets what was told about a budget that is gone', function () {
    $member = Tenants::member($this->workspace);
    $mine = Accounts::make($this->workspace, ['visibility' => 'private'], as: $member);
    $id = ($this->limit)();
    ($this->spend)(900, account: $mine, as: $member);
    expect($this->raised)->toBe([['budget', $id, '2026-12', 80, $member->id]]);
    Tenants::within($this->workspace, fn () => app(UpdateAccount::class)->handle($mine, ['visibility' => 'workspace']), as: $member);
    ($this->spend)(1);
    expect(array_slice($this->raised, 1))->toBe([['budget', $id, '2026-12', 80, null]]);
    ($this->client)()->deleteJson("/api/v1/budgets/{$id}")->assertNoContent();
    expect(Tenants::within($this->workspace, fn () => BudgetAlert::query()->count()))->toBe(0);
});

it('starts nothing for the others with private spending', function () {
    $member = Tenants::member($this->workspace);
    $mine = Accounts::make($this->workspace, ['visibility' => 'private'], as: $member);
    $other = Tenants::member($this->workspace);
    ($this->spend)(300, account: Accounts::make($this->workspace, ['visibility' => 'private'], as: $other), as: $other);
    ($this->spend)(700);
    // Made afterwards, so nobody was told that 80% have passed.
    $id = ($this->limit)(['amount' => money(800), 'alert_thresholds' => [80, 100]]);
    ($this->spend)(1, account: $mine, as: $member);
    expect($this->raised)->toBe([['budget', $id, '2026-12', 80, $member->id]]);
    // The next shared one tells everybody, and each what they see themselves.
    ($this->spend)(1);
    expect(array_slice($this->raised, 1))->toBe([['budget', $id, '2026-12', 80, null], ['budget', $id, '2026-12', 100, $other->id]]);

    // Shared and private spending of the same moment do not stand in each other's way.
    Queue::fake();
    ($this->spend)(1, account: $mine, as: $member);
    ($this->spend)(1);
    ($this->spend)(1);
    Queue::assertPushed(CheckBudgets::class, 2);
});

it('tells no member who may not see budgets', function () {
    $member = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Spender', ['accounts.view', 'transactions.view', 'transactions.create']));
    ($this->limit)();
    $mine = Accounts::make($this->workspace, ['visibility' => 'private'], as: $member);
    ($this->spend)(900, account: $mine, as: $member);
    ($this->spend)(1);
    expect($this->raised)->toBe([]);
});

it('tells nothing of spending that is taken back', function () {
    ($this->limit)();
    DB::beginTransaction();
    Tenants::as($this, $this->workspace->owner, $this->workspace)->postJson('/api/v1/transactions', ['type' => 'expense', 'account_id' => $this->account->id, 'amount' => money(900), 'lines' => [['category_id' => $this->food->id]]])->assertCreated();
    DB::rollBack();
    expect($this->raised)->toBe([]);
    ($this->spend)(900);
    expect($this->raised)->toHaveCount(1);
});
