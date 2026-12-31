<?php

use App\Modules\Accounts\Actions\UpdateAccount;
use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Budgets\Actions\SwitchBudgetMode;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Goals\Events\GoalReached;
use App\Modules\Goals\Models\GoalContribution;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/../../Reports/Tests/Helpers.php';

beforeEach(function () {
    Carbon::setTestNow('2026-12-20 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($this->workspace, 'goals', 'budgets');
    $this->owner = $this->workspace->owner;
    $this->account = Accounts::make($this->workspace);
    $this->goal = goalOf($this->workspace, 1000);
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->owner, $this->workspace);
    $this->add = fn (array $data, $user = null, $goal = null) => ($this->client)($user)->withHeader('Idempotency-Key', (string) Str::uuid())->postJson('/api/v1/goals/'.($goal ?? $this->goal)->id.'/contributions', $data);
    $this->raised = [];
    Event::listen(GoalReached::class, function (GoalReached $event) {
        $this->raised[] = $event->goalId;
    });
});

it('notes what is put aside, and takes it out again', function () {
    $added = ($this->add)(['amount' => money(400), 'contributed_on' => '2026-12-01', 'note' => 'Bonus'])->assertCreated()->assertContract();
    $id = $added->json('data.id');
    expect($added->json('data'))->toBe([
        'id' => $id, 'amount' => money(400), 'contributed_on' => '2026-12-01', 'note' => 'Bonus', 'transaction_id' => null, 'counts' => true,
        'created_by' => ['id' => $this->owner->id, 'name' => $this->owner->name], 'can' => ['delete' => true], 'created_at' => '2026-12-20T10:00:00Z',
    ])->and($added->json('meta.goal.saved'))->toBe(money(400))->and(balanceOf($this->account))->toBe(0);
    ($this->add)(['amount' => money(600)])->assertCreated()->assertJsonPath('data.contributed_on', '2026-12-20')->assertJsonPath('meta.goal.status', 'reached');
    ($this->add)(['amount' => money(50)])->assertCreated()->assertJsonPath('meta.goal.percent', 105);
    expect($this->raised)->toBe([$this->goal->id]);
    ($this->client)()->getJson("/api/v1/goals/{$this->goal->id}/contributions")->assertOk()->assertContract()->assertJsonPath('data.2', $added->json('data'));

    ($this->client)()->deleteJson("/api/v1/goals/{$this->goal->id}/contributions/{$id}")->assertNoContent()->assertContract();
    ($this->client)()->deleteJson("/api/v1/goals/{$this->goal->id}/contributions/{$id}")->assertApiError(404, 'not_found')->assertContract();
    expect(goalState($this->workspace, $this->goal))->toBe(['active', 650]);
    putAside($this->workspace, $this->goal, 350);
    // It got there again.
    expect($this->raised)->toHaveCount(2)
        ->and(logOf($this->workspace, $this->goal->id)->pluck('action')->all())->toBe(['goal.created', ...array_fill(0, 3, 'goal.contribution_added'), 'goal.contribution_removed', 'goal.contribution_added']);
});

it('adds it once for the same key', function () {
    $post = fn (int $amount) => ($this->client)()->withHeader('Idempotency-Key', 'one')->postJson("/api/v1/goals/{$this->goal->id}/contributions", ['amount' => money($amount)]);
    $first = $post(5)->assertCreated()->json();
    expect($post(5)->assertCreated()->json())->toBe($first);
    $post(6)->assertApiError(422, 'idempotency_key_reused')->assertContract();
    expect(goalState($this->workspace, $this->goal))->toBe(['active', 5]);
});

it('refuses bad input', function (array $data, string $field) {
    ($this->add)(['amount' => money(5), ...$data])->assertValidationFailed([$field])->assertContract();
    expect(goalState($this->workspace, $this->goal))->toBe(['active', 0]);
})->with([
    'nothing' => [['amount' => null], 'amount'],
    'zero' => [['amount' => ['amount' => 0, 'currency' => 'EGP']], 'amount'],
    'another currency' => [['amount' => ['amount' => 5, 'currency' => 'USD']], 'amount'],
    'tomorrow' => [['contributed_on' => '2026-12-21'], 'contributed_on'],
    'a note on two lines' => [['note' => "A\nB"], 'note'],
    'a long note' => [['note' => str_repeat('x', 201)], 'note'],
    'a transaction that is not there' => [['transaction_id' => '01j00000000000000000000000'], 'transaction_id'],
]);

it('takes nothing for an archived goal', function () {
    ($this->client)()->patchJson("/api/v1/goals/{$this->goal->id}", ['is_archived' => true])->assertOk();
    ($this->add)(['amount' => money(5)])->assertApiError(409, 'goal_is_archived')->assertContract();
});

it('counts one that names a transaction while that is posted', function () {
    $salary = Transactions::income($this->workspace, $this->account, 800, ['occurred_on' => '2026-12-05']);
    $added = ($this->add)(['amount' => money(500), 'transaction_id' => strtoupper($salary->id)])->assertCreated()->assertContract()
        ->assertJsonPath('data.contributed_on', '2026-12-05')->assertJsonPath('data.transaction_id', $salary->id);
    $other = goalOf($this->workspace, 300);
    // Over all goals not more than its amount.
    ($this->add)(['amount' => money(301), 'transaction_id' => $salary->id], goal: $other)->assertValidationFailed(['amount']);
    ($this->add)(['amount' => money(300), 'transaction_id' => $salary->id], goal: $other)->assertCreated()->assertJsonPath('meta.goal.status', 'reached');

    // Now the transaction has to be enough for them, in their currency.
    $dollars = Accounts::make($this->workspace, ['currency' => 'USD']);
    Rates::feed('2026-12-01', ['EGP' => '50']);
    $patch = fn (array $data) => ($this->client)()->patchJson("/api/v1/transactions/{$salary->id}", $data);
    $patch(['amount' => money(799)])->assertApiError(409, 'transaction_in_use')->assertContract()->assertJsonPath('error.details.module', 'goals');
    $patch(['account_id' => $dollars->id, 'amount' => money(900, 'USD')])->assertApiError(409, 'transaction_in_use');
    $patch(['amount' => money(900), 'occurred_on' => '2026-12-04'])->assertOk();
    // A deleted goal leaves its part.
    ($this->client)()->deleteJson("/api/v1/goals/{$other->id}")->assertNoContent();
    $patch(['amount' => money(500)])->assertOk();
    $patch(['amount' => money(499)])->assertApiError(409, 'transaction_in_use');

    putAside($this->workspace, $this->goal, 500);
    expect(goalState($this->workspace, $this->goal))->toBe(['reached', 1000])->and($this->raised)->toHaveCount(2);
    ($this->client)()->postJson("/api/v1/transactions/{$salary->id}/void", ['reason' => 'Wrong'])->assertOk();
    expect(goalState($this->workspace, $this->goal))->toBe(['active', 500]);
    $rows = ($this->client)()->getJson("/api/v1/goals/{$this->goal->id}/contributions")->assertOk()->assertContract()->json('data');
    expect(array_column($rows, 'counts', 'id')[$added->json('data.id')])->toBeFalse();
    ($this->add)(['amount' => money(1), 'transaction_id' => $salary->id])->assertValidationFailed(['transaction_id']);
    Transactions::assertBalanced($this->workspace);
});

it('takes any posted transaction in the currency of the goal', function () {
    [$out] = Transactions::transfer($this->workspace, $this->account, Accounts::make($this->workspace), 100);
    $spent = Transactions::expense($this->workspace, $this->account, 100);
    foreach ([$out, $spent] as $transaction) {
        ($this->add)(['amount' => money(100), 'transaction_id' => $transaction->id])->assertCreated();
    }
    Rates::feed('2026-12-01', ['EGP' => '50']);
    foreach ([Transactions::income($this->workspace, $this->account, 100, ['status' => 'pending']), Transactions::income($this->workspace, Accounts::make($this->workspace, ['currency' => 'USD']), 100)] as $transaction) {
        ($this->add)(['amount' => money(5), 'transaction_id' => $transaction->id])->assertValidationFailed(['transaction_id']);
    }
});

it('puts the money of a transfer aside once, whichever side is named', function () {
    [$out, $in] = Transactions::transfer($this->workspace, $this->account, $there = Accounts::make($this->workspace), 100);
    ($this->add)(['amount' => money(60), 'transaction_id' => $out->id])->assertCreated();
    ($this->add)(['amount' => money(41), 'transaction_id' => $in->id])->assertValidationFailed(['amount'])->assertContract();
    ($this->add)(['amount' => money(40), 'transaction_id' => $in->id])->assertCreated();
    $patch = fn (int $amount) => ($this->client)()->patchJson("/api/v1/transactions/{$in->id}", ['amount' => money($amount)]);
    $patch(99)->assertApiError(409, 'transaction_in_use');
    $patch(101)->assertOk();

    // Between two currencies it is a part of either side.
    Rates::feed('2026-12-01', ['EGP' => '50']);
    $dollars = Accounts::make($this->workspace, ['currency' => 'USD']);
    [$out, $in] = Transactions::transfer($this->workspace, $this->account, $dollars, 5000, ['received' => Money::of(101, 'USD')]);
    $abroad = goalOf($this->workspace, data: ['target' => Money::of(500, 'USD')]);
    ($this->add)(['amount' => money(2500), 'transaction_id' => $out->id])->assertCreated();
    ($this->add)(['amount' => money(51, 'USD'), 'transaction_id' => $in->id], goal: $abroad)->assertValidationFailed(['amount']);
    ($this->add)(['amount' => money(50, 'USD'), 'transaction_id' => $in->id], goal: $abroad)->assertCreated();

    // The other side is somebody's own later, and still the same money.
    $member = Tenants::member($this->workspace);
    [$out, $in] = Transactions::transfer($this->workspace, $this->account, $own = Accounts::make($this->workspace, as: $member), 100);
    ($this->add)(['amount' => money(100), 'transaction_id' => $in->id], $member)->assertCreated();
    Tenants::within($this->workspace, fn () => app(UpdateAccount::class)->handle($own, ['visibility' => 'private']), as: $member);
    ($this->add)(['amount' => money(1), 'transaction_id' => $out->id])->assertValidationFailed(['amount']);
});

it('tells nothing of what is taken back', function () {
    DB::beginTransaction();
    ($this->add)(['amount' => money(1000)])->assertCreated();
    DB::rollBack();
    expect($this->raised)->toBe([])->and(goalState($this->workspace, $this->goal))->toBe(['active', 0]);
});

it('takes no private transaction, and hides one that is hidden later', function () {
    $member = Tenants::member($this->workspace);
    $private = Transactions::income($this->workspace, Accounts::make($this->workspace, ['visibility' => 'private'], as: $member), 100, as: $member);
    $unknown = ($this->add)(['amount' => money(5), 'transaction_id' => '01j00000000000000000000000'], $member)->assertValidationFailed(['transaction_id'])->json('error');
    foreach ([$member, $this->owner] as $user) {
        expect(($this->add)(['amount' => money(5), 'transaction_id' => $private->id], $user)->assertValidationFailed(['transaction_id'])->json('error'))->toBe($unknown);
    }

    $own = Accounts::make($this->workspace, as: $member);
    $income = Transactions::income($this->workspace, $own, 1000, as: $member);
    putAside($this->workspace, $this->goal, 1000, $income, by: $member);
    Tenants::within($this->workspace, fn () => app(UpdateAccount::class)->handle($own, ['visibility' => 'private']), as: $member);
    $seen = fn ($user) => ($this->client)($user)->getJson("/api/v1/goals/{$this->goal->id}/contributions")->assertOk()->assertContract()->json('data.0');
    expect($seen($member)['transaction_id'])->toBe($income->id)->and($seen($this->owner)['transaction_id'])->toBeNull()->and($seen($this->owner)['counts'])->toBeTrue()
        ->and(logOf($this->workspace, $this->goal->id)->toJson())->not->toContain($income->id);
    // Somebody else adds to it, and learns nothing. The status follows when it is cancelled, and the log does not say who did it.
    ($this->client)($member)->postJson("/api/v1/transactions/{$income->id}/void", ['reason' => 'Wrong'])->assertOk();
    $last = logOf($this->workspace, $this->goal->id)->last();
    expect(goalState($this->workspace, $this->goal))->toBe(['active', 0])->and([$last->action, $last->user_id, $last->changes])->toEqual(['goal.updated', null, ['status' => ['old' => 'reached', 'new' => 'active']]]);
});

it('lets a household save together', function () {
    $member = Tenants::member($this->workspace);
    $viewer = Tenants::member($this->workspace, 'viewer');
    ($this->add)(['amount' => money(5)], $viewer)->assertApiError(403, 'forbidden')->assertContract();
    $mine = putAside($this->workspace, $this->goal, 7);
    $theirs = ($this->add)(['amount' => money(5)], $member)->assertCreated()->json('data.id');
    $rows = ($this->client)($member)->getJson("/api/v1/goals/{$this->goal->id}/contributions?limit=1")->assertOk();
    expect($rows->json('data.0.id'))->toBe($theirs)->and($rows->json('data.0.can.delete'))->toBeTrue()->and($rows->json('meta.next_cursor'))->not->toBeNull();
    ($this->client)($member)->getJson("/api/v1/goals/{$this->goal->id}/contributions?limit=1&cursor=".$rows->json('meta.next_cursor'))->assertOk()->assertJsonPath('data.0.id', $mine->id)->assertJsonPath('data.0.can.delete', false);
    $delete = fn ($user, string $id) => ($this->client)($user)->deleteJson("/api/v1/goals/{$this->goal->id}/contributions/{$id}");
    $delete($member, $mine->id)->assertApiError(403, 'forbidden')->assertContract();
    $delete($viewer, $theirs)->assertApiError(403, 'forbidden');
    // Not through another goal.
    ($this->client)()->deleteJson('/api/v1/goals/'.goalOf($this->workspace)->id."/contributions/{$theirs}")->assertApiError(404, 'not_found');
    $delete($member, $theirs)->assertNoContent();
    $delete($this->owner, $mine->id)->assertNoContent();
    expect(Tenants::within($this->workspace, fn () => GoalContribution::query()->count()))->toBe(0);
});

it('counts as savings in the percentages, without what was spent or cancelled', function () {
    Tenants::within($this->workspace, fn () => app(SwitchBudgetMode::class)->handle('percentage', ['needs' => 50, 'wants' => 30, 'savings' => 20]), as: $this->owner);
    Rates::feed('2026-12-02', ['EGP' => '50']);
    $aside = fn (?string $month = null) => array_map(fn (string $key) => ($this->client)()->getJson('/api/v1/budgets/status'.($month === null ? '' : "?month={$month}"))->assertOk()->assertContract()->json("data.percentage.{$key}"), ['groups.2.set_aside.amount', 'unconverted_currencies']);
    putAside($this->workspace, $this->goal, 100, data: ['contributed_on' => '2026-12-01']);
    putAside($this->workspace, $this->goal, 30, Transactions::income($this->workspace, $this->account, 30));
    putAside($this->workspace, $this->goal, 7, Transactions::expense($this->workspace, $this->account, 7));
    putAside($this->workspace, $this->goal, 9000, data: ['contributed_on' => '2026-11-30']);
    $void = Transactions::income($this->workspace, $this->account, 400);
    putAside($this->workspace, $this->goal, 400, $void);
    putAside($this->workspace, goalOf($this->workspace, data: ['target' => Money::of(50, 'USD')]), 2, data: ['contributed_on' => '2026-12-02']);
    putAside($this->workspace, goalOf($this->workspace, data: ['target' => Money::of(50, 'USD')]), 2, data: ['contributed_on' => '2026-12-01']);
    expect($aside())->toBe([630, ['USD']]);
    ($this->client)()->postJson("/api/v1/transactions/{$void->id}/void", ['reason' => 'x'])->assertOk();
    expect($aside())->toBe([230, ['USD']]);

    // Who may not see goals learns nothing of them, and not from the sums either.
    $planner = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Planner', ['budgets.view', 'transactions.view', 'accounts.view']));
    $status = fn ($user) => ($this->client)($user)->getJson('/api/v1/budgets/status')->assertOk()->assertContract()->json('data');
    $of = fn (array $savings): array => [$savings['set_aside'] ?? null, $savings['spent']['amount'], $savings['left']['amount'], $savings['percent']];
    [$all, $some] = [$status($this->owner), $status($planner)];
    expect($of($all['percentage']['groups'][2]))->toBe([money(230), 230, -224, 3833])->and($of($some['percentage']['groups'][2]))->toBe([null, 0, 6, 0])
        ->and($some['percentage']['unconverted_currencies'])->toBe([])->and($some['percentage']['groups'][0]['set_aside'])->toBe(money(0))
        ->and([$all['total']['spent'], $some['total']['spent']])->toBe([money(237), money(7)]);
    foreach ([[$this->owner, 230], [$planner, 0]] as [$user, $spent]) {
        $rows = widgetFor($this, $this->workspace, $user, 'budgets')['rows'];
        expect(array_column($rows, 'spent', 'id')['savings'])->toBe(money($spent));
    }
    ($this->client)()->deleteJson("/api/v1/goals/{$this->goal->id}")->assertNoContent();
    expect($aside())->toBe([100, ['USD']]);
    Features::disable($this->workspace, 'goals');
    expect($aside())->toBe([0, []]);
});
