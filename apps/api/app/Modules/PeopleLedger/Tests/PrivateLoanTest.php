<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\PostingRule;
use App\Modules\Transactions\Support\PostingRules;
use App\Modules\Transactions\Testing\Transactions;

require_once __DIR__.'/Helpers.php';

// Karim lends from an account only he sees. The debt is everybody's, and nothing else about it.
beforeEach(function () {
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($this->workspace, 'people_ledger');
    $this->lender = Tenants::member($this->workspace, 'admin');
    $this->lender->forceFill(['name' => 'Lender Nobody Knows'])->save();
    $this->safe = Accounts::make($this->workspace, ['name' => 'Hidden safe', 'visibility' => 'private'], 100000, $this->lender);
    $this->contact = contactOf($this->workspace, 'Sara');
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
    // Everything the owner reads in the log, not only the entries of the loan.
    $this->expectNobodyNamed = function (): void {
        $log = ($this->client)()->getJson('/api/v1/activity?limit=100')->assertOk()->assertJsonPath('meta.next_cursor', null)->getContent();
        expect($log)->toContain('category.created')->not->toContain($this->lender->id)->not->toContain('Lender Nobody Knows');
    };
    $this->loan = ($this->client)($this->lender)->postJson('/api/v1/loans', [
        'direction' => 'lent', 'contact_id' => $this->contact->id, 'amount' => money(40000), 'account_id' => $this->safe->id, 'title' => 'For the wedding', 'description' => 'From the ring I sold',
    ])->assertCreated()->assertJsonPath('data.transaction.is_hidden', false)->json('data');
});

afterEach(function () {
    Transactions::assertBalanced($this->workspace);
    assertDuesAddUp($this->workspace);
});

it('shows the others the debt and that there is something they do not see', function () {
    $id = $this->loan['id'];
    $money = $this->loan['transaction']['transaction_id'];
    $paid = ($this->client)($this->lender)->postJson("/api/v1/dues/{$id}/settle", ['account_id' => $this->safe->id, 'amount' => money(100)])->assertCreated()->json('data.payments.0.transaction_id');
    foreach (['owner' => null, 'member' => Tenants::member($this->workspace), 'admin' => Tenants::member($this->workspace, 'admin')] as $user) {
        $bodies = [];
        foreach (['loans', "loans/{$id}", 'people-balances', 'dues', "dues/{$id}", 'contacts', "contacts/{$this->contact->id}", "contacts/{$this->contact->id}/balance", 'transactions', 'accounts', 'categories', 'reports/trend', 'reports/cash-flow', 'reports/by-category', 'dashboard'] as $path) {
            $bodies[$path] = ($this->client)($user)->getJson("/api/v1/{$path}")->assertOk()->getContent();
        }
        $bodies['activity'] = ($this->client)()->getJson('/api/v1/activity?limit=100')->assertOk()->getContent();
        $bodies['log'] = json_encode(Tenants::within($this->workspace, fn () => ActivityLog::query()->visibleTo($this->workspace->owner_id)->get()->toArray()));
        foreach ($bodies as $path => $body) {
            foreach ([$money, $paid, $this->safe->id, 'Hidden safe', 'From the ring I sold'] as $secret) {
                expect($body)->not->toContain($secret);
            }
            if (in_array($path, ['reports/trend', 'reports/cash-flow', 'reports/by-category'], true)) {
                expect($body)->not->toContain('40000')->not->toContain('39900');
            }
        }
        expect(json_decode($bodies["loans/{$id}"], true)['data']['transaction'])
            ->toBe(['is_hidden' => true, 'transaction_id' => null, 'account' => null, 'amount' => null, 'occurred_on' => null, 'status' => null])
            ->and(json_decode($bodies['people-balances'], true)['data'][0]['receivable']['remaining_in_base'])->toBe(money(39900))
            ->and(json_decode($bodies['transactions'], true)['data'])->toBe([]);
        ($this->client)($user)->getJson("/api/v1/transactions/{$money}")->assertNotFound();
    }
});

it('does not say in the log who lent, or who cancelled it', function () {
    $entries = fn () => collect(($this->client)()->getJson('/api/v1/activity?limit=100')->assertOk()->json('data'))->where('subject.id', $this->loan['id']);
    ($this->client)($this->lender)->postJson("/api/v1/loans/{$this->loan['id']}/cancel")->assertOk();
    $rows = logOf($this->workspace, $this->loan['id']);
    expect($rows->pluck('action')->all())->toBe(['due.created', 'due.updated'])
        ->and($rows->flatMap(fn (ActivityLog $row) => [$row->user_id, $row->ip, $row->user_agent])->filter()->all())->toBe([])
        ->and(json_encode($entries()))->not->toContain($this->lender->id)->not->toContain('Lender Nobody Knows');

    // From a shared account everybody may know.
    $shared = loanOf($this->workspace, $this->contact, Accounts::make($this->workspace), as: $this->lender);
    expect(logOf($this->workspace, $shared->id)->pluck('user_id')->all())->toBe([$this->lender->id]);
});

it('names nobody anywhere in the log for the first loan, settlement or refused loan of a workspace', function () {
    ($this->expectNobodyNamed)();
    ($this->client)($this->lender)->postJson("/api/v1/dues/{$this->loan['id']}/settle", ['account_id' => $this->safe->id, 'amount' => money(100)])->assertCreated();
    ($this->expectNobodyNamed)();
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
    // Refused, and the category it needed is there all the same.
    ($this->client)($this->lender)->postJson('/api/v1/loans', ['direction' => 'borrowed', 'contact_id' => $this->contact->id, 'amount' => money(100), 'account_id' => $this->safe->id])
        ->assertApiError(409, 'loan_needs_approval');
    ($this->expectNobodyNamed)();
    $made = Tenants::within($this->workspace, fn () => ActivityLog::query()->where('action', 'category.created')->orderBy('id')->get());
    expect($made->map(fn (ActivityLog $row) => $row->changes['system_key'])->intersect(['loan_lent', 'loan_paid_back_to_me', 'loan_borrowed'])->values()->all())->toEqualCanonicalizing(['loan_lent', 'loan_paid_back_to_me', 'loan_borrowed'])
        ->and($made->flatMap(fn (ActivityLog $row) => [$row->user_id, $row->ip, $row->user_agent])->filter()->all())->toBe([]);
});

it('names nobody when the due of the loan is changed, cancelled, opened again or deleted at /dues', function () {
    $url = "/api/v1/dues/{$this->loan['id']}";
    foreach ([['title' => 'For the house'], ['is_cancelled' => true], ['is_cancelled' => false]] as $change) {
        ($this->client)($this->lender)->patchJson($url, $change)->assertOk();
        ($this->expectNobodyNamed)();
    }
    ($this->client)($this->lender)->postJson("/api/v1/loans/{$this->loan['id']}/cancel")->assertOk();
    ($this->client)($this->lender)->deleteJson($url)->assertNoContent();
    ($this->expectNobodyNamed)();
    $rows = logOf($this->workspace, $this->loan['id']);
    expect($rows->pluck('action')->all())->toBe(['due.created', 'due.updated', 'due.updated', 'due.updated', 'due.updated', 'due.deleted'])
        ->and($rows->flatMap(fn (ActivityLog $row) => [$row->user_id, $row->ip, $row->user_agent])->filter()->all())->toBe([]);

    // Of a loan from a shared account everybody may know.
    $shared = loanOf($this->workspace, $this->contact, Accounts::make($this->workspace), as: $this->lender);
    ($this->client)($this->lender)->patchJson("/api/v1/dues/{$shared->id}", ['title' => 'x'])->assertOk();
    ($this->client)($this->lender)->postJson("/api/v1/loans/{$shared->id}/cancel")->assertOk();
    ($this->client)($this->lender)->deleteJson("/api/v1/dues/{$shared->id}")->assertNoContent();
    expect(logOf($this->workspace, $shared->id)->pluck('user_id')->unique()->all())->toBe([$this->lender->id]);
});

it('does not let others cancel the money they do not see, and says only that', function () {
    $answer = ($this->client)()->postJson("/api/v1/loans/{$this->loan['id']}/cancel")->assertApiError(409, 'loan_transaction_hidden')->assertContract();
    expect($answer->getContent())->not->toContain($this->lender->id)->not->toContain('Lender');
    ($this->client)()->getJson("/api/v1/loans/{$this->loan['id']}")->assertJsonPath('data.can.cancel', false);
    expect(moneyOf($this->workspace, $this->loan['id'])->status)->toBe('posted')->and(balanceOf($this->safe))->toBe(60000);
    // Nor to turn the debt into something the money is not.
    ($this->client)()->patchJson("/api/v1/dues/{$this->loan['id']}", ['direction' => 'payable'])->assertApiError(409, 'loan_is_recorded');
});

it('follows the account when it is shared or hidden later', function () {
    $url = "/api/v1/loans/{$this->loan['id']}";
    $turn = fn (string $visibility) => ($this->client)($this->lender)->patchJson("/api/v1/accounts/{$this->safe->id}", ['visibility' => $visibility])->assertOk();
    $turn('workspace');
    ($this->client)()->getJson($url)->assertJsonPath('data.transaction', $this->loan['transaction']);
    $turn('private');
    ($this->client)()->getJson($url)->assertJsonPath('data.transaction.is_hidden', true)->assertJsonPath('data.transaction.transaction_id', null);
});
