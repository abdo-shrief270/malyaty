<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Actions\PostTransaction;
use App\Modules\Transactions\Actions\UpdateTransaction;
use App\Modules\Transactions\Events\TransactionPosted;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\PostingRule;
use App\Modules\Transactions\Support\PostingRules;
use App\Modules\Transactions\Support\TransactionHold;
use App\Modules\Transactions\Support\TransactionHolds;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;

require_once __DIR__.'/Helpers.php';

// Holds back what is more than 10.00 and no income, or goes to $this->rule->category.
beforeEach(function () {
    Carbon::setTestNow('2026-03-15 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    $this->owner = $this->workspace->owner;
    $this->account = Accounts::make($this->workspace, [], 10000);
    $this->rule = new class implements PostingRule
    {
        /** @var list<string> */
        public array $asked = [];

        /** @var list<string> */
        public array $looked = [];

        public ?string $category = null;

        public function holdsBack(Transaction $transaction): bool
        {
            $this->looked[] = $transaction->id;

            return ($transaction->type !== Transaction::INCOME && $transaction->amount->amount > 1000)
                || ($this->category !== null && $transaction->lines->contains('category_id', $this->category));
        }

        public function heldBack(Transaction $transaction): void
        {
            // Stored by now, with its lines.
            $this->asked[] = Transaction::query()->where('status', 'pending')->findOrFail($transaction->id)->lines()->firstOrFail()->transaction_id;
        }
    };
    app()->instance($this->rule::class, $this->rule);
    app(PostingRules::class)->register('approvals', $this->rule::class);
    $this->client = fn () => Tenants::as($this, $this->owner, $this->workspace);
    $this->record = fn (int $amount, array $more = []) => ($this->client)()->postJson('/api/v1/transactions', ['type' => 'expense', 'account_id' => $this->account->id, 'amount' => money($amount), ...$more])->assertCreated()->assertContract();
    $this->post = fn (string $id) => ($this->client)()->postJson("/api/v1/transactions/{$id}/post");
    $this->patch = fn (string $id, array $data) => ($this->client)()->patchJson("/api/v1/transactions/{$id}", $data);
});

afterEach(fn () => Transactions::assertBalanced($this->workspace));

it('is pending when a rule holds it back', function () {
    Event::fake([TransactionPosted::class]);
    ($this->record)(1000)->assertJsonPath('data.status', 'posted');
    $id = ($this->record)(1001)->assertJsonPath('data.status', 'pending')->json('data.id');
    $draft = ($this->record)(2000, ['status' => 'draft'])->assertJsonPath('data.status', 'draft')->json('data.id');
    ($this->post)($draft)->assertOk()->assertContract()->assertJsonPath('data.status', 'pending');
    expect($this->rule->asked)->toBe([$id, $draft])->and(balanceOf($this->account))->toBe(9000)
        // It was submitted. Nobody posted it.
        ->and(logOf($this->workspace, $draft)->pluck('action')->all())->toBe(['transaction.created', 'transaction.submitted']);
    ($this->client)()->postJson('/api/v1/transactions/transfer', ['from_account_id' => $this->account->id, 'to_account_id' => Accounts::make($this->workspace)->id, 'amount' => money(5000)])->assertCreated()->assertJsonPath('data.status', 'pending');
    Event::assertDispatchedTimes(TransactionPosted::class, 1);

    // What the module has let through it posts itself.
    Tenants::within($this->workspace, fn () => app(PostTransaction::class)->handle(stored($this->workspace, $id), approvedBy: $this->owner->id, by: 'approvals'), as: $this->owner);
    expect(stored($this->workspace, $id)->approved_by)->toBe($this->owner->id)->and(stored($this->workspace, $id)->status)->toBe('posted')->and(balanceOf($this->account))->toBe(7999);
});

it('asks about a pending one when it is posted, and leaves what the rule notes', function (Closure $pending) {
    $id = $pending($this);
    expect($this->rule->asked)->toBe([]);
    ($this->post)($id)->assertOk()->assertContract()->assertJsonPath('data.status', 'pending');
    expect($this->rule->asked)->toBe([$id])->and(balanceOf($this->account))->toBe(10000);
    // Again: the rule sees to it that this is one request.
    ($this->post)($id)->assertOk()->assertJsonPath('data.status', 'pending');
    ($this->client)()->postJson('/api/v1/transactions/bulk', ['ids' => [$id], 'action' => 'post'])->assertOk()->assertContract();
    expect($this->rule->asked)->toBe([$id, $id, $id])->and(stored($this->workspace, $id)->status)->toBe('pending')->and(balanceOf($this->account))->toBe(10000);
})->with([
    'recorded as pending' => [fn ($test) => ($test->record)(5000, ['status' => 'pending'])->json('data.id')],
    'submitted' => [function ($test) {
        $id = ($test->record)(5000, ['status' => 'draft'])->json('data.id');
        ($test->client)()->postJson("/api/v1/transactions/{$id}/submit")->assertOk();

        return $id;
    }],
]);

it('is asked when a posted one is to count for something else', function (Closure $change) {
    $id = ($this->record)(900)->json('data.id');
    $this->rule->category = categoryOf($this->workspace, 'Travel')->id;
    $before = stored($this->workspace, $id)->getRawOriginal();
    $logged = logOf($this->workspace, $id)->count();
    ($this->patch)($id, $change($this))->assertApiError(409, 'transaction_needs_approval')->assertContract();
    expect(stored($this->workspace, $id)->getRawOriginal())->toBe($before)->and(logOf($this->workspace, $id))->toHaveCount($logged)
        ->and(balanceOf($this->account))->toBe(9100)->and($this->rule->asked)->toBe([]);

    // The module that made the rule goes past it, and past no other.
    $update = fn (string $by) => Tenants::within($this->workspace, fn () => app(UpdateTransaction::class)->handle(stored($this->workspace, $id), ['amount' => Money::of(5000, 'EGP')], by: $by), as: $this->owner);
    expect(fn () => $update('claims'))->toThrow(fn (ApiException $e) => expect($e->errorCode)->toBe('transaction_needs_approval'));
    $update('approvals');
    expect(balanceOf($this->account))->toBe(5000);
})->with([
    'the amount' => [fn () => ['amount' => money(900000), 'description' => 'x', 'tag_ids' => []]],
    'the category' => [fn ($test) => ['lines' => [['category_id' => $test->rule->category]]]],
]);

it('looks at what counts only', function () {
    $id = ($this->record)(900)->json('data.id');
    $asked = function (array $data) use ($id): bool {
        $this->rule->looked = [];
        ($this->patch)($id, $data)->assertOk()->assertContract();

        return $this->rule->looked !== [];
    };
    expect($asked(['description' => 'x', 'tag_ids' => [tagOf($this->workspace, 'x')->id], 'lines' => [['note' => 'x']]]))->toBeFalse()
        ->and($asked(['amount' => money(900)]))->toBeFalse()
        ->and($asked(['amount' => money(800)]))->toBeTrue()
        ->and($asked(['occurred_on' => '2026-03-01']))->toBeTrue()
        ->and($asked(['contact_id' => contactOf($this->workspace)->id]))->toBeTrue()
        ->and($asked(['account_id' => Accounts::make($this->workspace)->id]))->toBeTrue();
    // The same lines in another order.
    $lines = ($this->patch)($id, ['lines' => [['amount' => money(300), 'category_id' => categoryOf($this->workspace, 'A')->id], ['amount' => money(500)]]])->assertOk()->json('data.lines');
    expect($asked(['lines' => array_map(fn (array $line) => ['id' => $line['id']], array_reverse($lines))]))->toBeFalse();
    // A draft counts for nothing yet.
    $draft = ($this->record)(900, ['status' => 'draft'])->json('data.id');
    $this->rule->looked = [];
    ($this->patch)($draft, ['amount' => money(5000)])->assertOk();
    expect($this->rule->looked)->toBe([]);
});

it('is asked about a transfer and about each of many', function () {
    [$out, $in] = Transactions::transfer($this->workspace, $this->account, Accounts::make($this->workspace), 900);
    ($this->patch)($in->id, ['amount' => money(5000)])->assertApiError(409, 'transaction_needs_approval');
    expect(balanceOf($this->account))->toBe(9100);

    $ids = [($this->record)(100)->json('data.id'), ($this->record)(200)->json('data.id')];
    $this->rule->category = categoryOf($this->workspace, 'Travel')->id;
    $errors = ($this->client)()->postJson('/api/v1/transactions/bulk', ['ids' => $ids, 'action' => 'set_category', 'category_id' => $this->rule->category])->assertApiError(422, 'bulk_refused')->assertContract()->json('error.details.errors');
    expect(array_keys($errors))->toEqualCanonicalizing($ids)->and($errors[$ids[0]]['code'])->toBe('transaction_needs_approval')
        ->and(stored($this->workspace, $ids[0])->lines[0]->category_id)->toBeNull();
});

it('stays behind a hold', function () {
    $id = ($this->record)(5000, ['status' => 'pending'])->json('data.id');
    app(TransactionHolds::class)->register('settlement', fn (array $ids): array => array_fill_keys(array_intersect($ids, [$id]), new TransactionHold('It pays a due.')));
    ($this->post)($id)->assertApiError(409, 'transaction_in_use');
    expect($this->rule->asked)->toBe([]);
});
