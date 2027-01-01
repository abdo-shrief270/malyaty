<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Budgets\Models\EnvelopeAllocation;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    goToMonth('2026-12');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($this->workspace, 'budgets');
    $this->account = Accounts::make($this->workspace);
    $this->food = categoryOf($this->workspace);
    $this->rent = categoryOf($this->workspace, 'Rent');
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
    planBy($this->workspace, 'envelope');
    // [category, amount, rollover]
    $this->fill = fn (array $rows, ?string $month = null) => ($this->client)()->putJson('/api/v1/envelopes'.($month === null ? '' : "?month={$month}"), ['envelopes' => array_map(
        fn (array $row) => ['category_id' => $row[0]->id, 'amount' => $row[1] === null ? null : money($row[1]), ...(isset($row[2]) ? ['rollover' => $row[2]] : [])], $rows)]);
    $this->spend = fn (int $amount, $category) => Transactions::expense($this->workspace, $this->account, $amount, ['lines' => [['category_id' => $category?->id]]]);
    $this->numbers = fn (array $data) => array_map(fn (string $key) => $data[$key]['amount'], ['income', 'from_before', 'allotted', 'to_allot']);
});

it('puts the income in envelopes and moves on what is left', function () {
    Transactions::income($this->workspace, $this->account, 100000);
    $answer = ($this->fill)([[$this->food, 30000, true], [$this->rent, 50000]])->assertOk()->assertContract()->json('data');
    expect(($this->numbers)($answer))->toBe([100000, 0, 80000, 20000])->and($answer['since'])->toBe('2026-12')
        ->and(array_combine(array_column(array_column($answer['envelopes'], 'category'), 'name'), array_column($answer['envelopes'], 'rollover')))->toEqual(['Food' => true, 'Rent' => false]);
    ($this->spend)(35000, $this->food);
    ($this->spend)(41000, $this->rent);
    ($this->spend)(300, null);
    $travel = categoryOf($this->workspace, 'Travel');
    ($this->spend)(700, $travel);

    goToMonth('2027-01');
    Transactions::income($this->workspace, $this->account, 1000);
    $january = envelopesOf($this, $this->workspace);
    // 20000 were left to allot, 9000 came back from the rent, and 1000 were spent without an envelope.
    expect(($this->numbers)($january))->toBe([1000, 28000, 0, 29000])
        ->and(usagesByName($january['envelopes']))->toEqual(['Food' => [0, -5000, 0, -5000, null], 'Rent' => [0, 0, 0, 0, null]])
        ->and($january['without_envelope'])->toBe(['spent' => money(0), 'left' => money(0), 'categories' => []]);
    $december = envelopesOf($this, $this->workspace, month: '2026-12');
    expect($december['without_envelope']['spent'])->toBe(money(1000))->and($december['without_envelope']['left'])->toBe(money(-1000))
        ->and(array_map(fn (array $row) => $row['category']['name'] ?? null, $december['without_envelope']['categories']))->toBe(['Travel', null]);

    // More than there is may be given, and `rollover` stays as it was when nobody says.
    $answer = ($this->fill)([[$this->food, 40000], [$travel, 0]])->assertOk()->json('data');
    expect(($this->numbers)($answer))->toBe([1000, 28000, 40000, -11000])->and(usagesByName($answer['envelopes'])['Food'])->toBe([40000, -5000, 0, 35000, 0]);
    // The widget and the status say the same of all together.
    expect(usageOf(budgetStatus($this, $this->workspace)['total']))->toBe([40000, -5000, 0, 35000, 0]);
    // As if nothing more happened.
    expect(($this->numbers)(envelopesOf($this, $this->workspace, month: '2027-03')))->toBe([0, -11000, 0, -11000]);
});

it('takes back what was said for a month, and changes earlier ones', function () {
    ($this->fill)([[$this->food, 100, true]]);
    goToMonth('2027-02');
    ($this->fill)([[$this->food, 50, false]]);
    ($this->fill)([[$this->food, 20]], '2027-01')->assertOk()->assertContract();
    // What was changed later counts in the months after it.
    expect(usageOf(envelopesOf($this, $this->workspace)['envelopes'][0]))->toBe([50, 120, 0, 170, 0]);
    ($this->fill)([[$this->food, null]])->assertOk()->assertContract();
    $february = envelopesOf($this, $this->workspace)['envelopes'][0];
    expect(usageOf($february))->toBe([0, 120, 0, 120, 0])->and($february['rollover'])->toBeTrue();
    foreach (['2026-12', '2027-01'] as $month) {
        ($this->fill)([[$this->food, null]], $month)->assertOk();
    }
    expect(envelopesOf($this, $this->workspace)['envelopes'])->toBe([])->and(Tenants::within($this->workspace, fn () => EnvelopeAllocation::query()->count()))->toBe(0);
    ($this->fill)([[$this->food, 1]], '2026-11')->assertValidationFailed(['month'])->assertContract();
    ($this->fill)([[$this->food, 1]], '2028-02')->assertOk();
    ($this->fill)([[$this->food, 1]], '2028-03')->assertValidationFailed(['month']);
});

it('spends from the envelope of the parent until a sub-category has its own', function () {
    $inside = categoryOf($this->workspace, 'Restaurants', parent: $this->food);
    ($this->fill)([[$this->food, 100]]);
    ($this->spend)(30, $inside);
    expect(usagesByName(envelopesOf($this, $this->workspace)['envelopes']))->toBe(['Food' => [100, 0, 30, 70, 30]]);
    ($this->fill)([[$inside, 10]]);
    expect(usagesByName(envelopesOf($this, $this->workspace)['envelopes']))->toEqual(['Food' => [100, 0, 0, 100, 0], 'Restaurants' => [10, 0, 30, -20, 300]]);
});

it('changes nothing with the same again, and all or nothing', function () {
    ($this->fill)([[$this->food, 100, true], [$this->rent, 0]]);
    $stored = fn () => Tenants::within($this->workspace, fn () => EnvelopeAllocation::query()->orderBy('id')->get()->toArray());
    $logged = fn () => logOf($this->workspace, $this->workspace->id)->where('action', 'envelopes.updated')->count();
    [$before, $count] = [$stored(), $logged()];
    ($this->fill)([[$this->food, 100, true], [$this->rent, 0, false]])->assertOk();
    expect($logged())->toBe($count)->and($count)->toBe(1);
    ($this->fill)([[$this->food, 5], [categoryOf($this->workspace, 'Pay', 'income'), 5]])->assertValidationFailed(['envelopes.1.category_id'])->assertContract();
    ($this->fill)([[$this->food, 5], [$this->food, 6]])->assertValidationFailed(['envelopes.0.category_id']);
    ($this->fill)([])->assertValidationFailed(['envelopes']);
    ($this->fill)([[$this->food, -1]])->assertValidationFailed(['envelopes.0.amount']);
    ($this->client)()->putJson('/api/v1/envelopes', ['envelopes' => [['category_id' => $this->food->id]]])->assertValidationFailed(['envelopes.0.amount']);
    ($this->client)()->putJson('/api/v1/envelopes', ['envelopes' => [['category_id' => $this->food->id, 'amount' => money(1, 'USD')]]])->assertValidationFailed(['envelopes.0.amount']);
    expect($stored())->toBe($before);
    // A category that is archived keeps its envelope, and gets no new one.
    foreach ([$this->food, $gone = categoryOf($this->workspace, 'Gone')] as $category) {
        ($this->client)()->patchJson("/api/v1/categories/{$category->id}", ['is_archived' => true])->assertOk();
    }
    ($this->fill)([[$this->food, 5]])->assertOk()->assertContract();
    ($this->fill)([[$gone, 5]])->assertValidationFailed(['envelopes.0.category_id']);
    ($this->client)()->deleteJson("/api/v1/categories/{$this->rent->id}")->assertApiError(409, 'category_in_use');
});

it('is for members who may, in their own workspace', function () {
    $viewer = Tenants::member($this->workspace, Role::VIEWER);
    $data = ['envelopes' => [['category_id' => $this->food->id, 'amount' => money(5)]]];
    ($this->client)($viewer)->getJson('/api/v1/envelopes')->assertOk();
    ($this->client)($viewer)->putJson('/api/v1/envelopes', $data)->assertApiError(403, 'forbidden')->assertContract();
    ($this->client)(Tenants::member($this->workspace, Tenants::role($this->workspace, 'Nothing', ['accounts.view'])))->getJson('/api/v1/envelopes')->assertApiError(403, 'forbidden');
    // They belong to everybody.
    ($this->fill)([[$this->food, 9]]);
    ($this->client)(Tenants::member($this->workspace, Tenants::role($this->workspace, 'Planner', ['budgets.view', 'budgets.update'])))->putJson('/api/v1/envelopes', $data)->assertOk();

    $other = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    Features::enable($other, 'budgets');
    planBy($other, 'envelope');
    Tenants::as($this, $other->owner, $other)->putJson('/api/v1/envelopes', $data)->assertValidationFailed(['envelopes.0.category_id']);
    expect(envelopesOf($this, $other)['envelopes'])->toBe([]);
});

it('shows each member what they see themselves', function () {
    $member = Tenants::member($this->workspace);
    [$mine, $theirs] = [Accounts::make($this->workspace, ['visibility' => 'private']), Accounts::make($this->workspace, ['visibility' => 'private'], as: $member)];
    ($this->fill)([[$this->food, 1000, true]]);
    ($this->spend)(100, $this->food);
    Transactions::expense($this->workspace, $mine, 7, ['lines' => [['category_id' => $this->food->id]]]);
    Transactions::expense($this->workspace, $theirs, 20, ['lines' => [['category_id' => $this->food->id]]], $member);
    Transactions::income($this->workspace, $theirs, 5000, as: $member);
    $seen = fn ($user) => [usageOf(envelopesOf($this, $this->workspace, $user)['envelopes'][0])[2], envelopesOf($this, $this->workspace, $user)['income']['amount'], budgetStatus($this, $this->workspace, $user)['expense']['amount']];
    expect($seen($this->workspace->owner))->toBe([107, 0, 107])->and($seen($member))->toBe([120, 5000, 120])->and($seen(Tenants::member($this->workspace, 'admin')))->toBe([100, 0, 100]);
});
