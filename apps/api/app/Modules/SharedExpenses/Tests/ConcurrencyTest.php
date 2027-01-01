<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Auth\Models\User;
use App\Modules\Contacts\Models\Due;
use App\Modules\SharedExpenses\Models\SharedExpense;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/ConcurrentSplitting.php';

// Real processes with real connections, as SettleConcurrencyTest of Contacts.
beforeEach(function () {
    DB::rollBack();
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    $this->owner = $this->workspace->owner;
    $this->actingAs($this->owner);
    $this->member = Tenants::member($this->workspace, 'admin');
    [$this->account, $this->other] = [Accounts::make($this->workspace, ['name' => 'A'], 100000, $this->owner), Accounts::make($this->workspace, ['name' => 'B'], 100000)];
    [$this->sara, $this->mona] = [contactOf($this->workspace, 'Sara'), contactOf($this->workspace, 'Mona')];
    $this->start = fn (array $pieces, int $pause = 0, ?User $as = null): InvokedProcess => startLending($this->workspace, $as ?? $this->member, $pieces, $pause, 'performSplitting', __DIR__.'/ConcurrentSplitting.php');
    $this->do = fn (array $work, ?User $as = null): string => Tenants::within($this->workspace, fn () => performSplitting($work), as: $as ?? $this->owner);
});

afterEach(function () {
    Transactions::assertBalanced($this->workspace);
    assertDuesAddUp($this->workspace);
    assertSplitsAddUp($this->workspace);
    DB::table('workspaces')->where('id', $this->workspace->id)->delete();
    DB::table('users')->whereIn('id', [$this->owner->id, $this->member->id])->delete();
});

it('splits one expense once', function () {
    $expense = Transactions::expense($this->workspace, $this->account, 300)->id;
    $other = ($this->start)([['split', $expense, [$this->sara->id]]], 400);
    expect(($this->do)(['split', $expense, [$this->mona->id]]))->toBe('expense_already_split')->and(answersOf($other))->toBe(['ok']);
});

// S is an expense of 300 from A that is shared with Sara, who owes 150: D. The first runs in another process and stays in its
// transaction.
it('decides on what the first of two left', function (array $first, array $second, string $answer, ?int $sara, int $settled) {
    $split = splitOf($this->workspace, $this->account, $this->sara, 300);
    $due = Tenants::within($this->workspace, fn () => $split->shares()->whereNotNull('due_id')->sole()->due_id);
    $ids = ['S' => $split->id, 'T' => $split->transaction_id, 'D' => $due, 'A' => $this->account->id, 'sara' => $this->sara->id, 'mona' => $this->mona->id];
    $of = function (mixed $part) use (&$of, $ids): mixed {
        return is_array($part) ? array_map($of, $part) : (is_string($part) ? $ids[$part] ?? $part : $part);
    };
    $other = ($this->start)([$of($first)], 400);
    expect(($this->do)($of($second)))->toBe($answer)->and(answersOf($other))->toBe(['ok']);
    $left = Tenants::within($this->workspace, fn () => Due::query()->findOrFail($due));
    expect([$left->status === Due::CANCELLED ? null : $left->amount->amount, $left->settled_amount])->toBe([$sara, $settled]);
})->with([
    'taking somebody off who is paying' => [['settle', 'D', 'A', 40], ['reshare', 'S', ['mona']], 'due_has_payments', 150, 40],
    'paying what is being taken off' => [['reshare', 'S', ['mona']], ['settle', 'D', 'A', 40], 'due_cancelled', null, 0],
    'lowering a share that is being paid' => [['settle', 'D', 'A', 150], ['reshare', 'S', ['sara', 'mona']], 'validation_failed', 150, 150],
    'paying a share that is being lowered' => [['reshare', 'S', ['sara', 'mona']], ['settle', 'D', 'A', 150], 'due_over_settled', 100, 0],
    'raising a share that is being paid' => [['settle', 'D', 'A', 150], ['burden', 'S', 'sara'], 'ok', 300, 150],
    'removing a split that is being paid' => [['settle', 'D', 'A', 1], ['unsplit', 'S'], 'due_has_payments', 150, 1],
    'paying a split that is being removed' => [['unsplit', 'S', true], ['settle', 'D', 'A', 1], 'due_cancelled', null, 0],
    'changing what is being removed' => [['unsplit', 'S'], ['reshare', 'S', ['mona']], 'not_found', null, 0],
    'removing it twice' => [['unsplit', 'S'], ['unsplit', 'S', true], 'not_found', null, 0],
    'two changes at once' => [['reshare', 'S', ['mona']], ['reshare', 'S', ['sara', 'mona']], 'ok', null, 0],
    'cancelling the expense while the split goes' => [['unsplit', 'S'], ['void', 'T'], 'ok', null, 0],
    'cancelling the expense while the split stays' => [['rename', 'S', 'Lunch'], ['void', 'T'], 'transaction_in_use', 150, 0],
    // The lines of a split do not add up to another amount.
    'changing the amount while the split stays' => [['rename', 'S', 'Lunch'], ['amount', 'T', 10], 'validation_failed', 150, 0],
]);

it('does not cancel or change an expense that is being split', function (array $change, string $answer) {
    $expense = Transactions::expense($this->workspace, $this->account, 300)->id;
    $other = ($this->start)([['split', $expense, [$this->sara->id]]], 400);
    expect(($this->do)([$change[0], $expense, ...array_slice($change, 1)]))->toBe($answer)->and(answersOf($other))->toBe(['ok']);
})->with([[['void'], 'transaction_in_use'], [['amount', 10], 'validation_failed']]);

it('sees that the account is hidden while an expense from it is split', function () {
    $expense = Transactions::expense($this->workspace, $this->account, 300)->id;
    $split = splitOf($this->workspace, $this->account, $this->sara, 300)->id;
    $hiding = ($this->start)([['hide', $this->account->id]], 600, $this->owner);
    expect(($this->do)(['split', $expense, [$this->sara->id]], $this->member))->toBe('validation_failed')->and(answersOf($hiding))->toBe(['ok']);
    ($this->do)(['share', $this->account->id]);
    $hiding = ($this->start)([['hide', $this->account->id]], 600, $this->owner);
    expect(($this->do)(['reshare', $split, [$this->mona->id]], $this->member))->toBe('not_found')->and(answersOf($hiding))->toBe(['ok']);

    // The other way round, whoever hides it waits for the split.
    ($this->do)(['share', $this->account->id]);
    $splitting = ($this->start)([['split', $expense, [$this->sara->id]]], 400);
    expect(($this->do)(['hide', $this->account->id]))->toBe('ok')->and(answersOf($splitting))->toBe(['ok'])
        ->and(Tenants::within($this->workspace, fn () => SharedExpense::query()->visibleTo($this->member->id)->count()))->toBe(0);
});

it('never lets splits, payments and accounts wait for each other', function () {
    $splits = array_map(fn (int $n) => splitOf($this->workspace, $n % 2 ? $this->account : $this->other, [$this->sara, $this->mona], 3000), range(1, 4));
    $dues = Tenants::within($this->workspace, fn () => Due::query()->pluck('id')->all());
    $expenses = array_map(fn () => Transactions::expense($this->workspace, $this->account, 90)->id, range(1, 6));
    $accounts = [$this->account->id, $this->other->id];
    $plan = function (int $seed) use ($splits, $dues, $expenses, $accounts): array {
        $random = new Randomizer(new Mt19937($seed));
        $pick = fn (array $from) => $from[$random->getInt(0, count($from) - 1)];
        $people = fn (): array => $pick([[$this->sara->id], [$this->mona->id], [$this->sara->id, $this->mona->id], [$this->mona->id, $this->sara->id]]);

        return array_map(fn () => match ($random->getInt(0, 10)) {
            0, 1, 2 => ['reshare', $pick($splits)->id, $people()],
            3, 4 => ['settle', $pick($dues), $pick($accounts), $random->getInt(1, 300)],
            5 => ['take_off', $pick($dues)],
            6 => ['split', $pick($expenses), $people()],
            7 => ['dine', $pick($accounts), $people(), $random->getInt(3, 90)],
            8 => [$pick(['hide', 'share', 'share']), $accounts[0]],
            9 => ['rename', $pick($splits)->id, $pick(['Lunch', 'Dinner'])],
            10 => $random->getInt(0, 5) === 0 ? ['unsplit', $pick($splits)->id, $pick([true, false])] : ['call_off', $pick($dues)],
        }, range(1, 50));
    };
    $others = array_map(fn (int $seed) => ($this->start)($plan($seed), as: $seed % 2 ? $this->owner : $this->member), range(1, 4));
    // A deadlock would be an error of the process and not an answer.
    $answers = array_merge(...array_map(answersOf(...), $others));
    expect(count(array_keys($answers, 'ok', true)))->toBeGreaterThan(50);
});
