<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Auth\Models\User;
use App\Modules\Contacts\Actions\CreateDue;
use App\Modules\Contacts\Models\Due;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Random\Engine\Mt19937;
use Random\Randomizer;

require_once __DIR__.'/../../Transactions/Tests/Helpers.php';
require_once __DIR__.'/ConcurrentPayments.php';

// Real processes with real connections, each running the Actions, as ConcurrencyTest of Transactions does it.
beforeEach(function () {
    DB::rollBack();
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    $this->owner = $this->workspace->owner;
    $this->actingAs($this->owner);
    $this->member = Tenants::member($this->workspace, 'admin');
    [$this->a, $this->b] = [Accounts::make($this->workspace, ['name' => 'A'], 100000), Accounts::make($this->workspace, ['name' => 'B'], 100000)];
    $this->contact = contactOf($this->workspace);
    $this->due = fn (int $amount = 100): string => Tenants::within($this->workspace, fn () => app(CreateDue::class)->handle([...dueData($this->contact), 'amount' => Money::of($amount, 'EGP')]), as: $this->owner)->id;
    $this->start = function (array $pieces, int $pause = 0, ?User $as = null): InvokedProcess {
        $process = Process::timeout(90)->env(['CONCURRENT_PAYMENTS' => json_encode([config('database.connections.pgsql'), $this->workspace->id, ($as ?? $this->member)->id, $pause, $pieces])])
            ->start([PHP_BINARY, __DIR__.'/ConcurrentPayments.php']);
        $process->waitUntil(fn (string $type, string $output) => str_contains($output, 'started') || $type === 'err');

        return $process;
    };
    $this->answers = function (InvokedProcess $process): array {
        $result = $process->wait();
        expect($result->errorOutput())->toBe('');

        return json_decode(str_replace('started', '', $result->output()), true) ?? $this->fail($result->output());
    };
    $this->do = fn (array $work): string => Tenants::within($this->workspace, fn () => performPayment($work), as: $this->owner);
    $this->state = fn (string $due): array => Tenants::within($this->workspace, fn () => array_values(Due::query()->withTrashed()->findOrFail($due)->only(['status', 'settled_amount'])));
});

afterEach(function () {
    Transactions::assertBalanced($this->workspace);
    assertDuesAddUp($this->workspace);
    DB::table('workspaces')->where('id', $this->workspace->id)->delete();
    DB::table('users')->whereIn('id', [$this->owner->id, $this->member->id])->delete();
});

/*
 * D is a due of 100, A and B are accounts, T an income of 100 in A, P one of 100 that pays D already, and Q a draft that is
 * to pay it. The first runs in another process and stays in its transaction, so the second waits and decides on what is
 * left. Whatever it answers, balances and dues add up afterwards.
 */
it('lets the second of two wait, and decides on what the first left', function (array $first, array $second, string $answer, string $status, int $settled) {
    $income = fn (string $status = 'posted') => Transactions::income($this->workspace, $this->a, 100, ['status' => $status])->id;
    $ids = ['D' => $due = ($this->due)(), 'A' => $this->a->id, 'B' => $this->b->id];
    $used = array_filter([...$first, ...$second], is_string(...));
    if (in_array('T', $used, true)) {
        $ids['T'] = $income();
    }
    foreach (['P' => 'posted', 'Q' => 'draft'] as $name => $of) {
        if (in_array($name, $used, true)) {
            $ids[$name] = $income($of);
            expect(($this->do)(['link', $due, $ids[$name], 100]))->toBe('ok');
        }
    }
    if (in_array('E', $used, true)) {
        $ids['E'] = ($this->due)();
    }
    $of = fn (array $work): array => array_map(fn (mixed $part) => $ids[$part] ?? $part, $work);
    $other = ($this->start)([$of($first)], 400);

    expect(($this->do)($of($second)))->toBe($answer)->and(($this->answers)($other))->toBe(['ok'])->and(($this->state)($due))->toBe([$status, $settled]);
})->with([
    'the rest twice, from one account' => [['settle', 'D', 'A'], ['settle', 'D', 'A'], 'due_over_settled', 'settled', 100],
    'the rest twice, from two accounts' => [['settle', 'D', 'A'], ['settle', 'D', 'B'], 'due_over_settled', 'settled', 100],
    'two parts that are too much together' => [['settle', 'D', 'A', 60], ['settle', 'D', 'B', 60], 'due_over_settled', 'partial', 60],
    'two parts that fit' => [['settle', 'D', 'A', 60], ['settle', 'D', 'B', 40], 'ok', 'settled', 100],
    'the rest after a part' => [['settle', 'D', 'A', 60], ['settle', 'D', 'B'], 'due_over_settled', 'partial', 60],
    'one that waits, then one that is too much' => [['settle', 'D', 'A', 60, 'draft'], ['settle', 'D', 'B', 60], 'due_over_settled', 'open', 0],
    'paying what is being cancelled' => [['cancel', 'D'], ['settle', 'D', 'A'], 'due_cancelled', 'cancelled', 0],
    'a draft for what is being cancelled' => [['cancel', 'D'], ['settle', 'D', 'A', 50, 'draft'], 'due_cancelled', 'cancelled', 0],
    'cancelling what is being paid' => [['settle', 'D', 'A', 1], ['cancel', 'D'], 'due_has_payments', 'partial', 1],
    'cancelling what is to be paid by a draft' => [['settle', 'D', 'A', 1, 'draft'], ['cancel', 'D'], 'due_has_payments', 'open', 0],
    'paying what is being deleted' => [['forget', 'D'], ['settle', 'D', 'A'], 'not_found', 'open', 0],
    'deleting what is being paid' => [['settle', 'D', 'A', 1], ['forget', 'D'], 'due_has_payments', 'partial', 1],
    'deleting what is to be paid by a draft' => [['settle', 'D', 'A', 1, 'draft'], ['forget', 'D'], 'due_has_payments', 'open', 0],
    'paying what is being lowered' => [['owe', 'D', 50], ['settle', 'D', 'A'], 'due_over_settled', 'open', 0],
    'paying the rest of what is being raised' => [['owe', 'D', 150], ['settle', 'D', 'A'], 'due_changed', 'open', 0],
    'paying a part of what is being raised' => [['owe', 'D', 150], ['settle', 'D', 'A', 100], 'ok', 'partial', 100],
    'lowering what is being paid' => [['settle', 'D', 'A', 60], ['owe', 'D', 50], 'validation_failed', 'partial', 60],
    'lowering it to what is being paid' => [['settle', 'D', 'A', 60], ['owe', 'D', 60], 'ok', 'settled', 60],
    'paying what turns around' => [['turn', 'D'], ['settle', 'D', 'A'], 'due_changed', 'open', 0],
    'voiding twice' => [['void', 'P'], ['void', 'P'], 'transaction_is_void', 'open', 0],
    'paying what a void gives back' => [['void', 'P'], ['settle', 'D', 'A'], 'due_over_settled', 'open', 0],
    'voiding while more is paid' => [['take_off', 'D'], ['void', 'P'], 'ok', 'open', 0],
    'taking off what is being voided' => [['void', 'P'], ['take_off', 'D'], 'ok', 'open', 0],
    'taking off what is being posted' => [['post', 'Q'], ['take_off', 'D'], 'ok', 'open', 0],
    'posting what is being taken off' => [['take_off', 'D'], ['post', 'Q'], 'ok', 'open', 0],
    'taking off twice' => [['take_off', 'D', null, 'P'], ['take_off', 'D'], 'not_found', 'open', 0],
    'cancelling what is being voided' => [['void', 'P'], ['cancel', 'D'], 'ok', 'cancelled', 0],
    'cancelling what is being posted' => [['post', 'Q'], ['cancel', 'D'], 'due_has_payments', 'settled', 100],
    'linking what is being voided' => [['void', 'T'], ['link', 'D', 'T', 100], 'validation_failed', 'open', 0],
    'voiding what is being linked' => [['link', 'D', 'T', 100], ['void', 'T'], 'ok', 'open', 0],
    'linking one transaction to two dues' => [['link', 'E', 'T', 60], ['link', 'D', 'T', 60], 'transaction_over_used', 'open', 0],
    'linking it twice to one due' => [['link', 'D', 'T', 10], ['link', 'D', 'T', 10], 'transaction_already_linked', 'partial', 10],
    'linking what is being changed' => [['amount', 'T', 50], ['link', 'D', 'T', 100], 'transaction_over_used', 'open', 0],
    'changing what is being linked' => [['link', 'D', 'T', 100], ['amount', 'T', 50], 'transaction_in_use', 'settled', 100],
    'deleting a draft while it is posted' => [['post', 'Q'], ['delete', 'Q'], 'transaction_not_a_draft', 'settled', 100],
    // It does not wait for the draft, which is there until the other one commits.
    'cancelling while the draft is deleted' => [['delete', 'Q'], ['cancel', 'D'], 'due_has_payments', 'open', 0],
]);

it('does not delete a due that is being paid, and keeps nobody waiting for its turn', function () {
    $due = ($this->due)();
    // The entry holds the balance, and the payment, which is written already, waits for it before it takes its turn.
    $entry = ($this->start)([['expense', $this->a->id, 5]], 3000);
    $payment = ($this->start)([['settle', $due, $this->a->id, 40]]);
    $isWaiting = fn (): bool => DB::table('pg_stat_activity')->whereRaw("datname = current_database() and wait_event_type = 'Lock'")->exists();
    for ($i = 0; $i < 100 && ! $isWaiting(); $i++) {
        usleep(20_000);
    }
    expect($isWaiting())->toBeTrue();

    expect(($this->do)(['forget', $due]))->toBe('due_busy')->and($entry->running())->toBeTrue()
        ->and(($this->answers)($entry))->toBe(['ok'])->and(($this->answers)($payment))->toBe(['ok'])->and(($this->state)($due))->toBe(['partial', 40]);
});

it('does not link a part as if it were all that is left', function () {
    $due = ($this->due)(60);
    $income = Transactions::income($this->workspace, $this->a, 100)->id;
    $other = ($this->start)([['owe', $due, 150]], 400);
    expect(($this->do)(['link', $due, $income]))->toBe('due_changed')->and(($this->answers)($other))->toBe(['ok'])
        ->and(($this->do)(['link', $due, $income]))->toBe('ok')->and(($this->state)($due))->toBe(['partial', 100]);
});

it('never lets payments, voids and dues wait for each other', function () {
    $dues = array_map(fn () => ($this->due)(1000), range(1, 4));
    $ids = [];
    // Each pays two dues, half of them in the opposite order.
    foreach (range(1, 8) as $n) {
        $ids[] = $id = Transactions::income($this->workspace, $n % 2 ? $this->a : $this->b, 100, ['status' => $n % 4 ? 'posted' : 'draft'])->id;
        $two = [$dues[$n % 4], $dues[($n + 1) % 4]];
        foreach ($n % 2 ? $two : array_reverse($two) as $due) {
            expect(($this->do)(['link', $due, $id, 30]))->toBe('ok');
        }
    }
    $accounts = [$this->a->id, $this->b->id];
    $plan = function (int $seed) use ($ids, $dues, $accounts): array {
        $random = new Randomizer(new Mt19937($seed));
        $pick = fn (array $from) => $from[$random->getInt(0, count($from) - 1)];

        return array_map(fn () => match ($random->getInt(0, 12)) {
            0, 1, 2 => ['settle', $pick($dues), $pick($accounts), $random->getInt(1, 150), $pick(['posted', 'posted', 'draft'])],
            3, 4 => ['link', $pick($dues), $pick($ids), $random->getInt(1, 40)],
            5, 6 => ['take_off', $pick($dues)],
            7 => ['owe', $pick($dues), $random->getInt(300, 1500)],
            8 => $pick([['cancel', $pick($dues)], ['post', $pick($ids)]]),
            9 => $random->getInt(0, 3) === 0 ? ['void', $pick($ids)] : ['expense', $pick($accounts), 5],
            10 => $random->getInt(0, 3) === 0 ? ['bulk', array_values(array_unique([$pick($ids), $pick($ids), $pick($ids)]))] : ['transfer', $accounts[0], $accounts[1], 5],
            11 => [$pick(['hide', 'share']), $accounts[0]],
            12 => ['forget', $pick($dues)],
        }, range(1, 60));
    };
    $others = array_map(fn (int $seed) => ($this->start)($plan($seed), as: $seed % 2 ? $this->owner : $this->member), range(1, 4));
    // A deadlock would be an error of the process and not an answer.
    $answers = array_merge(...array_map($this->answers, $others));
    expect(count(array_keys($answers, 'ok', true)))->toBeGreaterThan(60);
});

it('voids many at once that pay the same dues in another order', function () {
    [$one, $two] = [($this->due)(1000), ($this->due)(1000)];
    $sets = [[], []];
    foreach (range(0, 11) as $n) {
        $sets[$n % 2][] = $id = Transactions::income($this->workspace, $n % 2 ? $this->a : $this->b, 100)->id;
        foreach ($n % 2 ? [$one, $two] : [$two, $one] as $due) {
            expect(($this->do)(['link', $due, $id, 50]))->toBe('ok');
        }
    }
    $other = ($this->start)([['bulk', $sets[1]]]);
    expect(($this->do)(['bulk', $sets[0]]))->toBe('ok')->and(($this->answers)($other))->toBe(['ok'])
        ->and(($this->state)($one))->toBe(['open', 0])->and(($this->state)($two))->toBe(['open', 0]);
});
