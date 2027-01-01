<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Contacts\Models\Due;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\PeopleLedger\Support\Loans;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/ConcurrentLending.php';

// Real processes with real connections, as SettleConcurrencyTest of Contacts.
beforeEach(function () {
    DB::rollBack();
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    $this->owner = $this->workspace->owner;
    $this->actingAs($this->owner);
    $this->member = Tenants::member($this->workspace, 'admin');
    $this->account = Accounts::make($this->workspace, [], 100000, $this->owner);
    $this->contact = contactOf($this->workspace);
    $this->do = fn (array $work): string => Tenants::within($this->workspace, fn () => performLending($work), as: $this->owner);
});

afterEach(function () {
    Transactions::assertBalanced($this->workspace);
    assertDuesAddUp($this->workspace);
    DB::table('workspaces')->where('id', $this->workspace->id)->delete();
    DB::table('users')->whereIn('id', [$this->owner->id, $this->member->id])->delete();
});

// L is a loan of 100 from account A. The first runs in another process and stays in its transaction.
it('decides on what the first of two left', function (array $first, array $second, string $answer, string $status, int $settled, int $balance) {
    $loan = loanOf($this->workspace, $this->contact, $this->account, 100);
    $of = fn (array $work): array => array_map(fn (mixed $part) => ['L' => $loan->id, 'A' => $this->account->id][$part] ?? $part, $work);
    $other = startLending($this->workspace, $this->member, [$of($first)], 400);

    expect(($this->do)($of($second)))->toBe($answer)->and(answersOf($other))->toBe(['ok'])->and(balanceOf($this->account))->toBe($balance);
    $due = Tenants::within($this->workspace, fn () => Due::query()->findOrFail($loan->id));
    // Cancelled are both or neither.
    expect([$due->status, $due->settled_amount])->toBe([$status, $settled])
        ->and(moneyOf($this->workspace, $loan)->status)->toBe($status === Due::CANCELLED ? 'void' : 'posted');
})->with([
    'cancelling what is being paid back' => [['settle', 'L', 'A', 40], ['call_off', 'L'], 'due_has_payments', 'partial', 40, 99940],
    'paying back what is being cancelled' => [['call_off', 'L'], ['settle', 'L', 'A', 40], 'due_cancelled', 'cancelled', 0, 100000],
    'cancelling twice' => [['call_off', 'L'], ['call_off', 'L'], 'ok', 'cancelled', 0, 100000],
]);

it('sees that the account is hidden while a loan is recorded from it or cancelled', function () {
    $loan = loanOf($this->workspace, $this->contact, $this->account, 100, as: $this->owner);
    $hiding = startLending($this->workspace, $this->owner, [['hide', $this->account->id]], 400);
    $asMember = fn (array $work): string => Tenants::within($this->workspace, fn () => performLending($work), as: $this->member);
    expect($asMember(['lend', $this->contact->id, $this->account->id, 50]))->toBe('validation_failed')->and(answersOf($hiding))->toBe(['ok']);
    ($this->do)(['share', $this->account->id]);

    $hiding = startLending($this->workspace, $this->owner, [['hide', $this->account->id]], 400);
    expect($asMember(['call_off', $loan->id]))->toBe('loan_transaction_hidden')->and(answersOf($hiding))->toBe(['ok'])
        ->and(Tenants::within($this->workspace, fn () => Loans::query()->count()))->toBe(1)->and(balanceOf($this->account))->toBe(99900);

    // The other way round, whoever hides it waits for the loan, and the loan knows that it was shared.
    ($this->do)(['share', $this->account->id]);
    $lending = startLending($this->workspace, $this->member, [['lend', $this->contact->id, $this->account->id, 50]], 400);
    expect(($this->do)(['hide', $this->account->id]))->toBe('ok')->and(answersOf($lending))->toBe(['ok']);
    $actors = Tenants::within($this->workspace, fn () => ActivityLog::query()->where('action', 'due.created')->pluck('user_id')->all());
    expect($actors)->toEqualCanonicalizing([$this->owner->id, $this->member->id]);
});
