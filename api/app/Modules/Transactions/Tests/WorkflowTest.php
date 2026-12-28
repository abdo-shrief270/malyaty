<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Events\TransactionPosted;
use App\Modules\Transactions\Events\TransactionVoided;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    Carbon::setTestNow('2026-03-15 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    $this->account = Accounts::make($this->workspace, [], 10000);
    $this->client = fn () => Tenants::as($this, $this->workspace->owner, $this->workspace);
    // An expense of 1000 in this status.
    $this->in = function (string $status) {
        $transaction = Transactions::expense($this->workspace, $this->account, 1000, ['status' => $status === 'void' ? 'posted' : $status]);
        if ($status === 'void') {
            ($this->client)()->postJson("/api/v1/transactions/{$transaction->id}/void", ['reason' => 'x'])->assertOk();
        }

        return $transaction->id;
    };
});

afterEach(fn () => Transactions::assertBalanced($this->workspace));

it('counts only what is posted', function (string $status, int $balance) {
    ($this->in)($status);
    expect(balanceOf($this->account))->toBe($balance);
})->with([['draft', 10000], ['pending', 10000], ['posted', 9000], ['void', 10000]]);

it('goes only where the workflow goes', function (string $status, string $action, int $code, string $result, int $balance) {
    $id = ($this->in)($status);
    $response = $action === 'delete' ? ($this->client)()->deleteJson("/api/v1/transactions/{$id}")
        : ($action === 'update' ? ($this->client)()->patchJson("/api/v1/transactions/{$id}", ['amount' => money(3000)])
            : ($this->client)()->postJson("/api/v1/transactions/{$id}/{$action}", $action === 'void' ? ['reason' => 'x'] : []));
    $response->assertContract();
    $code < 300 ? $response->assertStatus($code) : $response->assertApiError($code, $result);
    if ($code === 200) {
        $response->assertJsonPath('data.status', $result);
    }
    expect(balanceOf($this->account))->toBe($balance);
})->with([
    ['draft', 'submit', 200, 'pending', 10000],
    ['draft', 'post', 200, 'posted', 9000],
    ['draft', 'update', 200, 'draft', 10000],
    ['draft', 'void', 409, 'transaction_wrong_status', 10000],
    ['draft', 'delete', 204, '', 10000],
    ['pending', 'submit', 409, 'transaction_wrong_status', 10000],
    ['pending', 'post', 200, 'posted', 9000],
    ['pending', 'update', 200, 'pending', 10000],
    ['pending', 'void', 200, 'void', 10000],
    ['pending', 'delete', 409, 'transaction_not_a_draft', 10000],
    ['posted', 'submit', 409, 'transaction_wrong_status', 9000],
    ['posted', 'post', 409, 'transaction_wrong_status', 9000],
    ['posted', 'update', 200, 'posted', 7000],
    ['posted', 'void', 200, 'void', 10000],
    ['posted', 'delete', 409, 'transaction_not_a_draft', 9000],
    ['void', 'submit', 409, 'transaction_is_void', 10000],
    ['void', 'post', 409, 'transaction_is_void', 10000],
    ['void', 'update', 409, 'transaction_is_void', 10000],
    ['void', 'void', 409, 'transaction_is_void', 10000],
    ['void', 'delete', 409, 'transaction_not_a_draft', 10000],
]);

it('names void to who tries to delete', function () {
    ($this->client)()->deleteJson('/api/v1/transactions/'.($this->in)('posted'))->assertApiError(409, 'transaction_not_a_draft')->assertJsonPath('error.details', ['status' => 'posted', 'use' => 'void']);
});

it('wants a reason for a void', function (array $body) {
    $id = ($this->in)('posted');
    ($this->client)()->postJson("/api/v1/transactions/{$id}/void", $body)->assertValidationFailed(['reason'])->assertContract();
})->with([[[]], [['reason' => '  ']], [['reason' => str_repeat('x', 501)]], [['reason' => ['x']]]]);

it('does not post what has not happened, nor in an archived account', function () {
    $planned = Transactions::expense($this->workspace, $this->account, data: ['status' => 'draft', 'occurred_on' => '2026-03-16']);
    ($this->client)()->postJson("/api/v1/transactions/{$planned->id}/post")->assertValidationFailed(['occurred_on'])->assertContract();
    ($this->client)()->patchJson('/api/v1/transactions/'.($this->in)('posted'), ['occurred_on' => '2026-03-16'])->assertValidationFailed(['occurred_on']);
    Carbon::setTestNow('2026-03-15 22:30:00'); // 16 March in Cairo.
    ($this->client)()->postJson("/api/v1/transactions/{$planned->id}/post")->assertOk();

    $draft = ($this->in)('draft');
    ($this->client)()->postJson("/api/v1/accounts/{$this->account->id}/archive")->assertOk();
    ($this->client)()->postJson("/api/v1/transactions/{$draft}/post")->assertValidationFailed(['account_id'])->assertContract();
});

it('tells other modules by id once it is stored', function () {
    Event::fake([TransactionPosted::class, TransactionVoided::class]);
    $draft = ($this->in)('draft');
    ($this->client)()->postJson("/api/v1/transactions/{$draft}/submit")->assertOk();
    Event::assertNothingDispatched();
    ($this->client)()->postJson("/api/v1/transactions/{$draft}/post")->assertOk();
    ($this->client)()->patchJson("/api/v1/transactions/{$draft}", ['amount' => money(1)])->assertOk();
    Event::assertDispatchedTimes(TransactionPosted::class, 1);
    ($this->client)()->postJson("/api/v1/transactions/{$draft}/void", ['reason' => 'x'])->assertOk();
    ($this->client)()->postJson('/api/v1/transactions/'.($this->in)('pending').'/void', ['reason' => 'x'])->assertOk();
    $voided = Event::dispatched(TransactionVoided::class)->map(fn (array $arguments) => $arguments[0]);
    expect($voided)->toHaveCount(2)->and($voided[0]->transactionId)->toBe($draft)->and($voided[0]->workspaceId)->toBe($this->workspace->id)
        ->and($voided->map(fn ($event) => $event->wasPosted)->all())->toBe([true, false]);
});
