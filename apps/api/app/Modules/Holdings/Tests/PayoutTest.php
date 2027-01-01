<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Holdings\Models\Holding;
use App\Modules\Holdings\Support\Payout;
use App\Modules\Scheduled\Actions\DeleteScheduledItem;
use App\Modules\Scheduled\Actions\ProcessDueOccurrences;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Models\Transaction;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    $this->travelTo('2026-10-15 09:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($this->workspace, 'holdings', 'scheduled');
    $this->bank = Accounts::make($this->workspace);
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
    $this->data = [
        'type' => 'certificate', 'name' => 'Savings certificate', 'purchase_amount' => money(30000000), 'purchased_on' => '2025-11-20', 'matures_on' => '2028-11-20',
        'return_rate' => '18', 'payout_frequency' => 'monthly', 'payout_account_id' => $this->bank->id,
    ];
    $this->add = fn (array $data = [], $user = null) => ($this->client)($user)->postJson('/api/v1/holdings', [...$this->data, ...$data])->assertCreated()->assertContract()->json('data');
    $this->change = fn (string $id, array $data, $user = null) => ($this->client)($user)->patchJson("/api/v1/holdings/{$id}", $data)->assertOk()->assertContract()->json('data');
    $this->item = fn (?string $id): ?ScheduledItem => Tenants::within($this->workspace, fn () => ScheduledItem::query()->find($id));
});

it('plans what it pays as income to confirm', function () {
    $holding = ($this->add)();
    // 300,000 × 18% / 12 = 4,500.
    expect($holding['payout'])->toMatchArray(['amount' => money(450000), 'is_typed' => false, 'next_on' => '2026-10-20', 'status' => 'planned', 'account' => ['id' => $this->bank->id, 'name' => $this->bank->name]]);
    $item = ($this->item)($holding['payout']['scheduled_item_id']);
    expect($item->only(['kind', 'title', 'frequency', 'starts_on', 'ends_on', 'posting_mode', 'account_id']))
        ->toBe(['kind' => 'recurring_income', 'title' => 'Savings certificate', 'frequency' => 'monthly', 'starts_on' => '2026-10-20', 'ends_on' => '2028-11-20', 'posting_mode' => 'confirm', 'account_id' => $this->bank->id])
        ->and(Tenants::within($this->workspace, fn () => $item->category->default_key))->toBe('savings_returns');
    // On its day it waits to be confirmed, and no balance changes by itself.
    $this->travelTo('2026-10-20 09:00:00');
    Tenants::within($this->workspace, fn () => app(ProcessDueOccurrences::class)->handle($item->id));
    $waiting = Tenants::within($this->workspace, fn () => Transaction::query()->sole());
    expect([$waiting->status, $waiting->amount->amount])->toBe(['pending', 450000])->and(balanceOf($this->bank))->toBe(0);
});

it('works out each kind of payout', function (array $data, ?int $amount, ?string $next) {
    $holding = new Holding(['type' => 'deposit', 'currency' => 'EGP', 'purchase_amount' => 10000000, 'return_rate' => '12.5000', ...$data]);
    expect([Payout::amount($holding)?->amount, Payout::next($holding, '2026-10-15')])->toBe([$amount, $next]);
})->with([
    [['payout_frequency' => 'monthly', 'matures_on' => '2027-01-31'], 104167, '2026-10-31'],
    [['payout_frequency' => 'monthly', 'matures_on' => '2027-03-31', 'purchased_on' => '2026-10-31'], 104167, '2026-11-30'],
    [['payout_frequency' => 'quarterly', 'matures_on' => '2027-11-15'], 312500, '2026-11-15'],
    [['payout_frequency' => 'yearly', 'matures_on' => '2030-10-14'], 1250000, '2027-10-14'],
    [['payout_frequency' => 'yearly', 'matures_on' => '2026-10-15'], 1250000, '2026-10-15'],
    [['payout_frequency' => 'yearly', 'matures_on' => '2026-10-14'], 1250000, null],
    [['payout_frequency' => 'monthly', 'purchased_on' => '2026-08-31'], 104167, '2026-10-31'],
    // It does not pay on the day it is bought.
    [['payout_frequency' => 'monthly', 'purchased_on' => '2026-10-15', 'matures_on' => '2029-10-15'], 104167, '2026-11-15'],
    [['payout_frequency' => 'monthly'], 104167, null],
    [['payout_frequency' => 'monthly', 'return_rate' => null, 'matures_on' => '2027-01-31'], null, '2026-10-31'],
    [['payout_frequency' => 'monthly', 'payout_amount' => 99999, 'return_rate' => null, 'matures_on' => '2027-01-31'], 99999, '2026-10-31'],
    // Six whole months, and 100 days.
    [['payout_frequency' => 'at_end', 'purchased_on' => '2026-08-31', 'matures_on' => '2027-02-28'], 625000, '2027-02-28'],
    [['payout_frequency' => 'at_end', 'purchased_on' => '2026-10-01', 'matures_on' => '2027-01-09'], 342466, '2027-01-09'],
    [['payout_frequency' => 'at_end', 'matures_on' => '2027-01-09'], null, '2027-01-09'],
]);

it('plans one payout at the end', function () {
    $holding = ($this->add)(['type' => 'deposit', 'payout_frequency' => 'at_end', 'purchased_on' => '2026-10-10', 'matures_on' => '2027-10-10']);
    expect($holding['payout'])->toMatchArray(['amount' => money(5400000), 'next_on' => '2027-10-10', 'status' => 'planned'])
        ->and(($this->item)($holding['payout']['scheduled_item_id'])->only(['starts_on', 'ends_on']))->toBe(['starts_on' => '2027-10-10', 'ends_on' => '2027-10-10']);
});

it('changes the plan with the holding, and ends it with it', function () {
    $holding = ($this->add)();
    $id = $holding['payout']['scheduled_item_id'];
    $other = Accounts::make($this->workspace);
    $change = fn (array $data) => ($this->change)($holding['id'], $data)['payout'];
    expect($change(['name' => 'Platinum', 'return_rate' => '20', 'payout_account_id' => $other->id]))->toMatchArray(['amount' => money(500000), 'scheduled_item_id' => $id]);
    expect(($this->item)($id)->only(['title', 'account_id']))->toBe(['title' => 'Platinum', 'account_id' => $other->id])->and(($this->item)($id)->amount->amount)->toBe(500000);
    // Other days: the plan goes on from the next of them.
    expect($change(['matures_on' => '2029-11-25', 'payout_frequency' => 'quarterly'])['next_on'])->toBe('2026-11-25')
        ->and(($this->item)($id)->only(['frequency', 'starts_on', 'ends_on']))->toBe(['frequency' => 'quarterly', 'starts_on' => '2026-11-25', 'ends_on' => '2029-11-25']);
    // The same days to an earlier end.
    $change(['matures_on' => '2027-11-25']);
    expect(($this->item)($id)->only(['starts_on', 'ends_on']))->toBe(['starts_on' => '2026-11-25', 'ends_on' => '2027-11-25']);

    // Sold before the first payout: nothing is left to plan.
    expect(($this->change)($holding['id'], ['is_archived' => true])['payout'])->toMatchArray(['status' => 'incomplete', 'next_on' => null, 'scheduled_item_id' => null])->and(($this->item)($id))->toBeNull();
    expect($change(['is_archived' => false])['status'])->toBe('not_planned')->and($change(['plan_payouts' => true])['status'])->toBe('planned');
    expect($change(['plan_payouts' => false])['status'])->toBe('not_planned')->and($change(['payout_frequency' => null]))->toBeNull();
});

it('ends on the last day when it is sold after some payouts, and goes on when it is brought back', function () {
    $holding = ($this->add)();
    $id = $holding['payout']['scheduled_item_id'];
    $this->travelTo('2026-12-01 09:00:00');
    ($this->change)($holding['id'], ['is_archived' => true]);
    expect(($this->item)($id)->only(['starts_on', 'ends_on']))->toBe(['starts_on' => '2026-10-20', 'ends_on' => '2026-12-01']);
    ($this->change)($holding['id'], ['is_archived' => false]);
    expect(($this->item)($id)->only(['starts_on', 'ends_on', 'status']))->toBe(['starts_on' => '2026-10-20', 'ends_on' => '2028-11-20', 'status' => 'active']);
    ($this->client)()->deleteJson("/api/v1/holdings/{$holding['id']}")->assertNoContent();
    expect(($this->item)($id))->toBeNull();
});

it('is saved without a plan, and says why', function () {
    expect(($this->add)(['plan_payouts' => false])['payout'])->toMatchArray(['status' => 'not_planned', 'scheduled_item_id' => null])
        ->and(($this->add)(['payout_account_id' => null])['payout']['status'])->toBe('incomplete')
        ->and(($this->add)(['return_rate' => null])['payout']['status'])->toBe('incomplete');
    Features::disable($this->workspace, 'planning', 'forecast', 'calendar', 'scheduled');
    $holding = ($this->add)(['plan_payouts' => true]);
    expect($holding['payout'])->toMatchArray(['status' => 'module_off', 'scheduled_item_id' => null, 'next_on' => '2026-10-20']);
    Features::enable($this->workspace, 'scheduled');
    expect(($this->client)()->getJson("/api/v1/holdings/{$holding['id']}")->json('data.payout.status'))->toBe('not_planned')
        ->and(($this->change)($holding['id'], ['plan_payouts' => true])['payout']['status'])->toBe('planned');
});

it('keeps the plan right while the module is switched off', function () {
    $holding = ($this->add)();
    $id = $holding['payout']['scheduled_item_id'];
    Features::disable($this->workspace, 'planning', 'forecast', 'calendar', 'scheduled');
    expect(($this->change)($holding['id'], ['return_rate' => '20'])['payout'])->toMatchArray(['status' => 'module_off', 'scheduled_item_id' => $id]);
    Features::enable($this->workspace, 'scheduled');
    expect(($this->item)($id)->amount->amount)->toBe(500000)->and(($this->client)()->getJson("/api/v1/holdings/{$holding['id']}")->json('data.payout.status'))->toBe('planned');
});

it('takes a plan that somebody deleted for gone', function () {
    $holding = ($this->add)();
    Tenants::within($this->workspace, fn () => app(DeleteScheduledItem::class)->handle(($this->item)($holding['payout']['scheduled_item_id'])), as: $this->workspace->owner);
    expect(($this->change)($holding['id'], ['name' => 'X'])['payout'])->toMatchArray(['status' => 'not_planned', 'scheduled_item_id' => null]);
});

it('plans only for who may plan', function () {
    $role = Tenants::role($this->workspace, 'Keeper', ['accounts.view', 'holdings.view', 'holdings.create', 'holdings.update']);
    expect(($this->add)([], Tenants::member($this->workspace, $role))['payout']['status'])->toBe('not_planned');
});

it('pays into an account as private as it is', function () {
    $member = Tenants::member($this->workspace);
    $private = Accounts::make($this->workspace, ['visibility' => 'private'], as: $member);
    $post = fn (array $data, $user = null) => ($this->client)($user)->postJson('/api/v1/holdings', [...$this->data, ...$data]);
    $post(['payout_account_id' => $private->id], $member)->assertApiError(422, 'validation_failed')->assertJsonStructure(['error' => ['details' => ['fields' => ['payout_account_id']]]]);
    $post(['visibility' => 'private'], $member)->assertApiError(422, 'validation_failed');
    // For somebody else it is not there.
    $unknown = $post(['payout_account_id' => '01jaaaaaaaaaaaaaaaaaaaaaaa'])->assertApiError(422, 'validation_failed')->json('error');
    expect($post(['payout_account_id' => $private->id])->assertApiError(422, 'validation_failed')->json('error'))->toBe($unknown);

    $holding = $post(['visibility' => 'private', 'payout_account_id' => $private->id], $member)->assertCreated()->json('data');
    $item = ($this->item)($holding['payout']['scheduled_item_id']);
    expect([$item->visibility, $item->owner_user_id])->toBe(['private', $member->id]);
    ($this->client)($member)->patchJson("/api/v1/holdings/{$holding['id']}", ['visibility' => 'workspace'])->assertApiError(422, 'validation_failed');
    ($this->change)($holding['id'], ['visibility' => 'workspace', 'payout_account_id' => $this->bank->id], $member);
    expect(($this->item)($item->id)->only(['visibility', 'account_id']))->toBe(['visibility' => 'workspace', 'account_id' => $this->bank->id]);
    // Its account is hidden later by its owner: the others see neither it nor the plan, and can still change the rest.
    $mine = Accounts::make($this->workspace, as: $member);
    ($this->change)($holding['id'], ['payout_account_id' => $mine->id], $member);
    ($this->client)($member)->patchJson("/api/v1/accounts/{$mine->id}", ['visibility' => 'private'])->assertOk();
    expect(($this->change)($holding['id'], ['name' => 'Y'])['payout'])->toMatchArray(['account' => null, 'scheduled_item_id' => null])
        ->and(($this->client)($member)->getJson("/api/v1/holdings/{$holding['id']}")->json('data.payout'))->toMatchArray(['account' => ['id' => $mine->id, 'name' => $mine->name], 'scheduled_item_id' => $item->id]);
});
