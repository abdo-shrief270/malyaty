<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Categories\Models\Category;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\PostingRule;
use App\Modules\Transactions\Support\PostingRules;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    Carbon::setTestNow('2027-01-12 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($this->workspace, 'cost_centers');
    $this->account = Accounts::make($this->workspace);
    $this->car = carOf($this->workspace);
    $this->path = "/api/v1/cost-centers/{$this->car->id}/logs";
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
    $this->post = fn (array $data, $user = null) => ($this->client)($user)->postJson($this->path, $data);
    $this->logs = fn ($user = null) => ($this->client)($user)->getJson($this->path)->assertOk()->assertContract()->json('data');
    $this->paid = ['fuel_liters' => '42', 'odometer' => 90750, 'is_full_tank' => true, 'logged_on' => '2027-01-10', 'amount' => money(63000), 'account_id' => $this->account->id];
});

it('records the expense with the log, in the category for fuel', function () {
    $created = ($this->post)([...$this->paid, 'note' => 'Motorway'])->assertCreated()->assertContract();
    $log = $created->json('data');
    $expense = $log['expense']['transaction_id'];
    expect($log)->toBe([
        'id' => $log['id'], 'logged_on' => '2027-01-10', 'odometer' => 90750, 'fuel_liters' => '42', 'is_full_tank' => true, 'note' => 'Motorway',
        'expense' => ['transaction_id' => $expense, 'amount' => money(63000), 'total' => money(63000), 'status' => 'posted'],
        'can' => ['update' => true, 'delete' => true, 'cancel_transaction' => true], 'created_at' => '2027-01-12T10:00:00Z',
    ])->and(($this->logs)())->toBe([$log])->and(balanceOf($this->account))->toBe(-63000);
    $transaction = ($this->client)()->getJson("/api/v1/transactions/{$expense}")->assertOk()->assertContract()->json('data');
    expect([$transaction['type'], $transaction['occurred_on'], $transaction['description'], $transaction['lines'][0]['category']['name'], $transaction['lines'][0]['cost_center_id']])
        ->toBe(['expense', '2027-01-10', 'Nissan Sunny', 'Fuel', $this->car->id])
        ->and(logOf($this->workspace, $log['id'])->pluck('action')->all())->toBe(['asset_log.created']);

    // The log follows the expense, and its day is its own.
    ($this->client)()->patchJson("/api/v1/transactions/{$expense}", ['amount' => money(64000), 'occurred_on' => '2027-01-09'])->assertOk();
    expect(($this->logs)()[0])->toMatchArray(['logged_on' => '2027-01-10', 'expense' => ['transaction_id' => $expense, 'amount' => money(64000), 'total' => money(64000), 'status' => 'posted']]);
    ($this->client)()->patchJson("/api/v1/transactions/{$expense}", ['lines' => [['amount' => money(60000), 'cost_center_id' => $this->car->id], ['amount' => money(4000)]]])->assertOk();
    // It says when it is a part of more.
    expect(($this->logs)()[0]['expense'])->toBe(['transaction_id' => $expense, 'amount' => money(60000), 'total' => money(64000), 'status' => 'posted']);
    ($this->client)()->patchJson("/api/v1/transactions/{$expense}", ['lines' => [['amount' => money(64000)]]])->assertOk();
    expect(($this->logs)()[0])->toMatchArray(['expense' => null, 'can' => ['update' => true, 'delete' => true, 'cancel_transaction' => false]]);
    Transactions::assertBalanced($this->workspace);
});

it('takes the category that was chosen, and none when the one for fuel is gone or nothing was filled in', function () {
    $category = fn (string $key): Category => Tenants::within($this->workspace, fn () => Category::query()->where('default_key', $key)->firstOrFail());
    $food = $category('food');
    $named = function (array $data) {
        $log = ($this->post)($data)->assertCreated()->json('data');

        return ($this->client)()->getJson("/api/v1/transactions/{$log['expense']['transaction_id']}")->json('data.lines.0.category.id');
    };
    $plain = ['amount' => money(5), 'account_id' => $this->account->id];
    expect($named(['odometer' => 1, ...$plain]))->toBeNull()->and($named(['odometer' => 2, 'category_id' => strtoupper($food->id), ...$plain]))->toBe($food->id)
        ->and($named(['fuel_liters' => '5', ...$plain]))->toBe($category('fuel')->id);
    ($this->client)()->patchJson("/api/v1/categories/{$category('fuel')->id}", ['is_archived' => true])->assertOk();
    expect($named(['fuel_liters' => '5', ...$plain]))->toBeNull();
    $salary = Tenants::within($this->workspace, fn () => Category::query()->where('kind', 'income')->firstOrFail())->id;
    ($this->post)(['fuel_liters' => '5', 'category_id' => $salary, ...$plain])->assertValidationFailed(['category_id'])->assertContract();
});

it('makes it once for the same key', function () {
    $post = fn () => ($this->client)()->withHeader('Idempotency-Key', 'one')->postJson($this->path, $this->paid);
    $first = $post()->assertCreated()->json();
    expect($post()->assertCreated()->json())->toBe($first)->and(($this->logs)())->toHaveCount(1)->and(balanceOf($this->account))->toBe(-63000);
});

it('refuses bad input', function (array $data, string $field) {
    ($this->post)($data)->assertValidationFailed([$field])->assertContract();
    expect(balanceOf($this->account))->toBe(0)->and(($this->logs)())->toBe([]);
})->with([
    'nothing' => [[], 'odometer'],
    'only a note' => [['note' => 'X'], 'odometer'],
    'no litres' => [['fuel_liters' => '0.00'], 'fuel_liters'],
    'litres as a number' => [['fuel_liters' => 42.5], 'fuel_liters'],
    'three decimals' => [['fuel_liters' => '1.234'], 'fuel_liters'],
    'less than nothing' => [['fuel_liters' => '-4'], 'fuel_liters'],
    'an odometer below zero' => [['odometer' => -1], 'odometer'],
    'an odometer beyond all cars' => [['odometer' => 10000000], 'odometer'],
    'a full tank of nothing' => [['odometer' => 5, 'is_full_tank' => true], 'is_full_tank'],
    'a full tank that is no boolean' => [['fuel_liters' => '5', 'is_full_tank' => 'yes'], 'is_full_tank'],
    'tomorrow' => [['odometer' => 5, 'logged_on' => '2027-01-13'], 'logged_on'],
    'a day that is none' => [['odometer' => 5, 'logged_on' => '2027-02-30'], 'logged_on'],
    'a long note' => [['odometer' => 5, 'note' => str_repeat('x', 201)], 'note'],
    'money without an account' => [['odometer' => 5, 'amount' => ['amount' => 5, 'currency' => 'EGP']], 'account_id'],
    'an account without money' => [['odometer' => 5, 'account_id' => '01jabcdefghjkmnpqrstvwxyz1'], 'amount'],
    'an account that is not there' => [['odometer' => 5, 'amount' => ['amount' => 5, 'currency' => 'EGP'], 'account_id' => '01jabcdefghjkmnpqrstvwxyz1'], 'account_id'],
    'no money' => [['odometer' => 5, 'amount' => ['amount' => 0, 'currency' => 'EGP'], 'account_id' => '01jabcdefghjkmnpqrstvwxyz1'], 'amount'],
    'an expense that is not there' => [['odometer' => 5, 'transaction_id' => '01jabcdefghjkmnpqrstvwxyz1'], 'transaction_id'],
    'a category without money' => [['fuel_liters' => '5', 'category_id' => '01jabcdefghjkmnpqrstvwxyz1'], 'amount'],
    'a category for an expense that is there' => [['odometer' => 5, 'transaction_id' => '01jabcdefghjkmnpqrstvwxyz1', 'category_id' => '01jabcdefghjkmnpqrstvwxyz1'], 'category_id'],
]);

it('takes either a new expense or one that is there, in the currency of its account', function () {
    $there = Transactions::expense($this->workspace, $this->account)->id;
    ($this->post)([...$this->paid, 'transaction_id' => $there])->assertValidationFailed(['amount'])->assertContract();
    ($this->post)([...$this->paid, 'amount' => money(5, 'USD')])->assertValidationFailed(['amount']);
});

it('never lets the odometer go down from one day to the next', function () {
    foreach (['2027-01-03' => 1000, '2027-01-05' => 1100, '2027-01-08' => 1300] as $day => $odometer) {
        fuelLogOf($this->workspace, $this->car, ['logged_on' => $day, 'odometer' => $odometer]);
    }
    fuelLogOf($this->workspace, $this->car, ['logged_on' => '2027-01-06']);
    $try = fn (string $day, int $odometer) => ($this->post)(['logged_on' => $day, 'odometer' => $odometer]);
    $try('2027-01-07', 1099)->assertValidationFailed(['odometer'])->assertContract()->assertJsonPath('error.details.neighbour', ['logged_on' => '2027-01-05', 'odometer' => 1100]);
    $try('2027-01-07', 1301)->assertValidationFailed(['odometer'])->assertContract()->assertJsonPath('error.details.neighbour', ['logged_on' => '2027-01-08', 'odometer' => 1300]);
    $try('2027-01-09', 1299)->assertValidationFailed(['odometer']);
    $try('2027-01-01', 1001)->assertValidationFailed(['odometer']);
    foreach ([['2027-01-07', 1100], ['2027-01-07', 1300], ['2027-01-05', 1050], ['2027-01-09', 1300]] as [$day, $odometer]) {
        $try($day, $odometer)->assertCreated();
    }

    // Corrected afterwards, by the same rule, and never against itself.
    $last = ($this->logs)()[0];
    $patch = fn (array $data) => ($this->client)()->patchJson("{$this->path}/{$last['id']}", $data);
    $patch(['odometer' => 9000])->assertOk()->assertContract()->assertJsonPath('data.odometer', 9000);
    $patch(['odometer' => 1290])->assertValidationFailed(['odometer'])->assertJsonPath('error.details.neighbour.odometer', 1300);
    $patch(['logged_on' => '2027-01-02'])->assertValidationFailed(['odometer'])->assertContract();
    $patch(['odometer' => 1310])->assertOk();
    $patch(['odometer' => null])->assertValidationFailed(['odometer']);
    ($this->client)()->getJson("/api/v1/cost-centers/{$this->car->id}")->assertJsonPath('data.odometer', ['value' => 1310, 'logged_on' => '2027-01-09']);
});

it('corrects a log without touching its expense', function () {
    $log = ($this->post)($this->paid)->json('data');
    $patch = fn (array $data) => ($this->client)()->patchJson("{$this->path}/{$log['id']}", $data);
    $patch(['logged_on' => '2027-01-11', 'fuel_liters' => '41.5', 'is_full_tank' => false, 'note' => 'X'])->assertOk()->assertContract()
        ->assertJsonPath('data.fuel_liters', '41.50')->assertJsonPath('data.expense', $log['expense']);
    $patch(['fuel_liters' => '41.50'])->assertOk();
    foreach (['amount' => money(5), 'account_id' => $this->account->id, 'transaction_id' => $log['expense']['transaction_id'], 'category_id' => $log['id']] as $field => $value) {
        $patch([$field => $value])->assertValidationFailed([$field])->assertContract();
    }
    $patch(['logged_on' => '2027-01-13'])->assertValidationFailed(['logged_on']);
    $patch(['is_full_tank' => true])->assertOk();
    $patch(['fuel_liters' => null])->assertOk()->assertJsonPath('data.is_full_tank', false);
    $patch(['is_full_tank' => true])->assertValidationFailed(['is_full_tank']);
    expect(logOf($this->workspace, $log['id'])->pluck('action')->all())->toBe(['asset_log.created', 'asset_log.updated', 'asset_log.updated', 'asset_log.updated'])
        ->and(Tenants::within($this->workspace, fn () => Transaction::query()->findOrFail($log['expense']['transaction_id'])->occurred_on))->toBe('2027-01-10');
});

it('takes an expense that is recorded already', function () {
    $lines = fn (?string ...$cars) => ['lines' => array_map(fn (?string $car) => ['cost_center_id' => $car, 'amount' => Money::of(1000, 'EGP')], $cars)];
    $other = carOf($this->workspace)->id;
    $expense = fn (?string ...$cars) => Transactions::expense($this->workspace, $this->account, 1000 * count($cars), ['occurred_on' => '2027-01-07', ...$lines(...$cars)])->id;
    $take = fn (string $id) => ($this->post)(['fuel_liters' => '10', 'transaction_id' => $id]);

    // One without a cost center gets it, and the log gets its day.
    $plain = $expense(null);
    $take(strtoupper($plain))->assertCreated()->assertContract()->assertJsonPath('data.logged_on', '2027-01-07')->assertJsonPath('data.expense', ['transaction_id' => $plain, 'amount' => money(1000), 'total' => money(1000), 'status' => 'posted']);
    ($this->client)()->getJson("/api/v1/transactions/{$plain}")->assertJsonPath('data.lines.0.cost_center_id', $this->car->id);
    $take($plain)->assertApiError(409, 'transaction_has_log')->assertContract();
    $take($expense($this->car->id, null, $this->car->id))->assertCreated()->assertJsonPath('data.expense.amount', money(2000))->assertJsonPath('data.expense.total', money(3000));

    foreach ([$expense($other), $expense(null, null), Transactions::income($this->workspace, $this->account, 5)->id, Transactions::transfer($this->workspace, $this->account, Accounts::make($this->workspace), 5)[0]->id] as $wrong) {
        $take($wrong)->assertValidationFailed(['transaction_id'])->assertContract();
    }
    // Not one that is somebody else's to change, unless it says the car already.
    $member = Tenants::member($this->workspace);
    ($this->post)(['fuel_liters' => '10', 'transaction_id' => $expense(null)], $member)->assertValidationFailed(['transaction_id']);
    ($this->post)(['fuel_liters' => '10', 'transaction_id' => $expense($this->car->id)], $member)->assertCreated();
});

it('keeps the log without money when the expense is cancelled', function () {
    $log = ($this->post)($this->paid)->json('data');
    ($this->client)()->postJson("/api/v1/transactions/{$log['expense']['transaction_id']}/void", ['reason' => 'Wrong'])->assertOk();
    expect(($this->logs)())->toBe([[...$log, 'expense' => null, 'can' => ['update' => true, 'delete' => true, 'cancel_transaction' => false]]]);
    ($this->post)(['fuel_liters' => '1', 'transaction_id' => $log['expense']['transaction_id']])->assertValidationFailed(['transaction_id']);
    // There is nothing left to cancel.
    ($this->client)()->deleteJson("{$this->path}/{$log['id']}?cancel_transaction=true")->assertNoContent();
});

it('asks what happens to the expense when a log is deleted', function () {
    [$kept, $gone] = [($this->post)($this->paid)->json('data'), ($this->post)([...$this->paid, 'odometer' => 90760])->json('data')];
    ($this->client)()->deleteJson("{$this->path}/{$kept['id']}?cancel_transaction=maybe")->assertValidationFailed(['cancel_transaction'])->assertContract();
    ($this->client)()->deleteJson("{$this->path}/{$kept['id']}")->assertNoContent()->assertContract();
    expect(balanceOf($this->account))->toBe(-126000);
    ($this->client)()->deleteJson("{$this->path}/{$gone['id']}?cancel_transaction=true")->assertNoContent();
    expect(balanceOf($this->account))->toBe(-63000)->and(($this->logs)())->toBe([])
        ->and(Tenants::within($this->workspace, fn () => Transaction::query()->findOrFail($gone['expense']['transaction_id'])->status))->toBe('void');
    ($this->client)()->deleteJson("{$this->path}/{$gone['id']}?cancel_transaction=true")->assertApiError(404, 'not_found')->assertContract();

    // Their log, and somebody else's expense.
    $member = Tenants::member($this->workspace);
    $theirs = ($this->post)(['fuel_liters' => '1', 'transaction_id' => Transactions::expense($this->workspace, $this->account, data: ['lines' => [['cost_center_id' => $this->car->id]]])->id], $member)->assertCreated();
    expect($theirs->json('data.can'))->toBe(['update' => true, 'delete' => true, 'cancel_transaction' => false]);
    ($this->client)($member)->deleteJson("{$this->path}/{$theirs->json('data.id')}?cancel_transaction=1")->assertApiError(403, 'forbidden')->assertContract();
    ($this->client)($member)->deleteJson("{$this->path}/{$theirs->json('data.id')}")->assertNoContent();
    Transactions::assertBalanced($this->workspace);
});

it('says when the expense has to wait', function () {
    $rule = new class implements PostingRule
    {
        public function holdsBack(Transaction $transaction): bool
        {
            return true;
        }

        public function heldBack(Transaction $transaction): void {}
    };
    app()->instance($rule::class, $rule);
    app(PostingRules::class)->register('approvals', $rule::class);
    ($this->post)($this->paid)->assertCreated()->assertContract()->assertJsonPath('data.expense.status', 'pending');
    expect(balanceOf($this->account))->toBe(0);
    ($this->client)()->getJson("/api/v1/cost-centers/{$this->car->id}/summary")->assertOk()->assertJsonPath('data.cost', money(0));
});

it('records nothing on an archived one, and corrects what is there', function () {
    $log = ($this->post)($this->paid)->json('data');
    ($this->client)()->patchJson("/api/v1/cost-centers/{$this->car->id}", ['is_archived' => true])->assertOk();
    foreach ([['odometer' => 99999], $this->paid, ['fuel_liters' => '1', 'transaction_id' => Transactions::expense($this->workspace, $this->account)->id]] as $data) {
        ($this->post)($data)->assertApiError(409, 'cost_center_is_archived')->assertContract();
    }
    ($this->client)()->patchJson("{$this->path}/{$log['id']}", ['odometer' => 90751])->assertOk();
    ($this->client)()->deleteJson("{$this->path}/{$log['id']}?cancel_transaction=true")->assertNoContent();
});

it('shows others a log without its private expense, and never whose it is', function () {
    $member = Tenants::member($this->workspace);
    $hidden = Accounts::make($this->workspace, ['name' => 'Secret box', 'visibility' => 'private'], as: $member);
    $paid = ['fuel_liters' => '10', 'logged_on' => '2027-01-11', 'amount' => money(77700), 'account_id' => $hidden->id];
    $mine = ($this->post)($paid, $member)->assertCreated()->json('data');
    $expense = $mine['expense']['transaction_id'];
    $seen = ($this->logs)()[0];
    expect($seen)->toBe([...$mine, 'expense' => null, 'can' => ['update' => true, 'delete' => true, 'cancel_transaction' => false]])->and(($this->logs)($member)[0])->toBe($mine);
    ($this->post)(['fuel_liters' => '1', 'transaction_id' => $expense])->assertValidationFailed(['transaction_id']);
    ($this->post)([...$paid, 'logged_on' => '2027-01-12'])->assertValidationFailed(['account_id']);

    ($this->client)($member)->patchJson("{$this->path}/{$mine['id']}", ['note' => 'X', 'fuel_liters' => '11'])->assertOk();
    $second = ($this->post)([...$paid, 'logged_on' => '2027-01-12'], $member)->json('data.id');
    ($this->client)($member)->deleteJson("{$this->path}/{$second}?cancel_transaction=true")->assertNoContent();
    $third = ($this->post)([...$paid, 'logged_on' => '2027-01-12'], $member)->json('data.id');
    ($this->client)($member)->deleteJson("{$this->path}/{$third}")->assertNoContent();

    // All of the log of activity that somebody else reads.
    $activity = ($this->client)()->getJson('/api/v1/activity?limit=100')->assertOk()->assertJsonPath('meta.next_cursor', null);
    $about = collect($activity->json('data'))->filter(fn (array $entry) => str_starts_with($entry['action'], 'asset_log.'));
    expect($about->pluck('action')->countBy()->all())->toEqual(['asset_log.created' => 3, 'asset_log.updated' => 1, 'asset_log.deleted' => 2])
        ->and(json_encode($about->values()))->not->toContain($member->id)->not->toContain($member->name)
        ->and($activity->getContent())->not->toContain($expense)->not->toContain('77700')->not->toContain($hidden->id)->not->toContain('Secret box');

    // Somebody else deletes it and does not touch what they do not see, nor are they told that there is something.
    ($this->client)()->deleteJson("{$this->path}/{$mine['id']}?cancel_transaction=true")->assertNoContent()->assertContract();
    expect(Tenants::within($this->workspace, fn () => Transaction::query()->findOrFail($expense)->status))->toBe('posted');
    Transactions::assertBalanced($this->workspace);
});
