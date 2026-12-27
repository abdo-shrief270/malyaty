<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Auth\Models\User;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Actions\CheckBalances;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Models\TransactionTemplate;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Random\Engine\Mt19937;
use Random\Randomizer;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/Concurrent.php';

// Real processes with real connections, each running the Actions. A second connection sees only what is committed, so
// these tests leave the transaction of the test and clean up themselves.
beforeEach(function () {
    DB::rollBack();
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    $this->owner = $this->workspace->owner;
    $this->member = Tenants::member($this->workspace, 'admin');
    [$this->a, $this->b] = [Accounts::make($this->workspace, ['name' => 'A'], 100000), Accounts::make($this->workspace, ['name' => 'B'], 100000)];
    // The first process: with a pause it does its work and stays in its transaction that many milliseconds.
    $this->start = function (array $pieces, int $pause = 0, ?User $as = null): InvokedProcess {
        $process = Process::timeout(60)->env(['CONCURRENT_WORK' => json_encode([config('database.connections.pgsql'), $this->workspace->id, ($as ?? $this->owner)->id, $pause, $pieces])])
            ->start([PHP_BINARY, __DIR__.'/Concurrent.php']);
        $process->waitUntil(fn (string $type, string $output) => str_contains($output, 'started') || $type === 'err');

        return $process;
    };
    $this->answers = function (InvokedProcess $process): array {
        $result = $process->wait();
        expect($result->errorOutput())->toBe('');

        return json_decode(str_replace('started', '', $result->output()), true) ?? $this->fail($result->output());
    };
    $this->do = fn (array $work, ?User $as = null): string => Tenants::within($this->workspace, fn () => perform($work), as: $as ?? $this->owner);
    $this->visibilities = fn (): array => Tenants::within($this->workspace, fn () => Transaction::query()->withTrashed()->join('accounts', 'accounts.id', '=', 'transactions.account_id')
        ->whereRaw('(transactions.visibility, transactions.owner_user_id) is distinct from (accounts.visibility, accounts.owner_user_id)')->pluck('transactions.id')->all());
});

afterEach(function () {
    Transactions::assertBalanced($this->workspace);
    expect(($this->visibilities)())->toBe([]);
    DB::table('workspaces')->where('id', $this->workspace->id)->delete();
    DB::table('users')->whereIn('id', [$this->owner->id, $this->member->id])->delete();
});

it('lets the second of two wait, and decides on what the first left', function (string $status, array $first, array $second, string $answer, int $balance) {
    $id = Transactions::expense($this->workspace, $this->a, 100, ['status' => $status])->id;
    $other = ($this->start)([[$first[0], $id, ...array_slice($first, 1)]], 400);

    expect(($this->do)([$second[0], $id, ...array_slice($second, 1)]))->toBe($answer)
        ->and(($this->answers)($other))->toBe(['ok'])->and(balanceOf($this->a))->toBe($balance);
})->with([
    'two edits' => ['posted', ['amount', 300], ['amount', 500], 'ok', 99500],
    'an edit after a void' => ['posted', ['void'], ['amount', 500], 'transaction_is_void', 100000],
    'a void after an edit' => ['posted', ['amount', 300], ['void'], 'ok', 100000],
    'void twice' => ['posted', ['void'], ['void'], 'transaction_is_void', 100000],
    'post twice' => ['draft', ['post'], ['post'], 'transaction_wrong_status', 99900],
    'an edit after a post' => ['draft', ['post'], ['amount', 500], 'ok', 99500],
    'a post after an edit' => ['draft', ['amount', 300], ['post'], 'ok', 99700],
    'deleting what was posted' => ['draft', ['post'], ['delete'], 'transaction_not_a_draft', 99900],
    'posting what was deleted' => ['draft', ['delete'], ['post'], 'not_found', 100000],
]);

it('changes both sides of a transfer from either side', function () {
    [$out, $in] = Transactions::transfer($this->workspace, $this->a, $this->b, 100);
    $other = ($this->start)([['amount', $out->id, 300]], 400);
    expect(($this->do)(['void', $in->id]))->toBe('ok')->and(($this->answers)($other))->toBe(['ok'])
        ->and([balanceOf($this->a), balanceOf($this->b)])->toBe([100000, 100000]);
});

it('hides what is being recorded, and records nothing in what is being hidden', function () {
    $id = Transactions::expense($this->workspace, $this->a, 100, as: $this->member)->id;
    // Recorded, changed and named in a template by the other member, and not committed.
    $other = ($this->start)([['expense', $this->a->id, 7], ['amount', $id, 200], ['template', $this->a->id]], 400, $this->member);
    expect(($this->do)(['hide', $this->a->id]))->toBe('ok')->and(($this->answers)($other))->toBe(['ok', 'ok', 'ok']);
    expect(Tenants::within($this->workspace, fn () => Transaction::query()->visibleTo($this->member)->count()))->toBe(0)
        ->and(Tenants::within($this->workspace, fn () => Transaction::query()->visibleTo($this->owner)->count()))->toBe(2)
        ->and(Tenants::within($this->workspace, fn () => TransactionTemplate::query()->firstOrFail()->accountIds()))->toBe([]);

    ($this->do)(['share', $this->a->id]);
    foreach ([['expense', $this->a->id, 7, 'validation_failed'], ['amount', $id, 300, 'not_found'], ['void', $id, 'not_found'], ['template', $this->a->id, 'validation_failed']] as $work) {
        $answer = array_pop($work);
        $other = ($this->start)([['hide', $this->a->id]], 300);
        expect(($this->do)($work, $this->member))->toBe($answer)->and(($this->answers)($other))->toBe(['ok']);
        ($this->do)(['share', $this->a->id]);
    }
});

it('makes whoever changes a transaction wait for a row that is pointing at it', function () {
    $id = Transactions::expense($this->workspace, $this->a, 100)->id;
    $other = ($this->start)([['hold', $id]], 500);
    $started = microtime(true);
    expect(($this->do)(['void', $id]))->toBe('ok')->and(microtime(true) - $started)->toBeGreaterThan(0.3)->and(($this->answers)($other))->toBe(['ok']);
});

it('never lets transfers in opposite directions wait for each other', function () {
    $transfers = array_map(fn () => Transactions::transfer($this->workspace, $this->a, $this->b, 100), range(1, 6));
    $mixed = function (bool $turned) use ($transfers): array {
        $work = [];
        foreach ($transfers as $n => [$out, $in]) {
            [$from, $to] = $turned ? [$this->b, $this->a] : [$this->a, $this->b];
            $work = [...$work, ['transfer', $from->id, $to->id, 10], ['amount', $turned ? $in->id : $out->id, 100 + $n], ['transfer', $from->id, $to->id, 20], ['amount', $turned ? $in->id : $out->id, 200 + $n]];
        }

        return [...$work, ...$work];
    };
    $others = [($this->start)($mixed(true)), ($this->start)($mixed(false), as: $this->member), ($this->start)($mixed(true), as: $this->member)];
    foreach ($mixed(false) as $work) {
        expect(($this->do)($work))->toBe('ok');
    }
    foreach ($others as $other) {
        expect(array_unique(($this->answers)($other)))->toBe(['ok']);
    }
    expect(balanceOf($this->a) + balanceOf($this->b))->toBe(200000);
});

it('survives everything at once, and the check finds nothing while it goes on', function () {
    $c = Accounts::make($this->workspace, ['name' => 'C'], 100000);
    $ids = [];
    foreach (range(1, 8) as $n) {
        $ids[] = Transactions::expense($this->workspace, [$this->a, $this->b, $c][$n % 3], 100, ['status' => $n % 2 ? 'draft' : 'posted'], $n % 2 ? $this->owner : $this->member)->id;
        [$out, $in] = Transactions::transfer($this->workspace, [$this->a, $this->b, $c][$n % 3], [$this->b, $c, $this->a][$n % 3], 100, ['status' => $n % 2 ? 'posted' : 'draft']);
        array_push($ids, $out->id, $in->id);
    }
    $accounts = [$this->a->id, $this->b->id, $c->id];
    $plan = function (int $seed) use ($ids, $accounts, $c): array {
        $random = new Randomizer(new Mt19937($seed));
        $pick = fn (array $from) => $from[$random->getInt(0, count($from) - 1)];

        return array_map(fn () => match ($random->getInt(0, 9)) {
            0 => ['expense', $pick($accounts), 5],
            1, 2 => ['transfer', $pick($accounts), $pick($accounts), 5],
            3, 4 => ['amount', $pick($ids), $random->getInt(1, 500)],
            5 => ['account', $pick($ids), $pick($accounts)],
            6 => ['post', $pick($ids)],
            7 => $random->getInt(0, 3) === 0 ? ['void', $pick($ids)] : ['amount', $pick($ids), 9],
            8 => $random->getInt(0, 4) === 0 ? ['bulk', array_values(array_unique([$pick($ids), $pick($ids), $pick($ids)]))] : ['template', $pick($accounts)],
            9 => [$pick(['hide', 'share']), $c->id],
        }, range(1, 60));
    };
    $others = array_map(fn (int $seed) => ($this->start)($plan($seed), as: $seed % 2 ? $this->owner : $this->member), range(1, 4));
    $checks = 0;
    while (array_filter($others, fn (InvokedProcess $process) => $process->running()) !== [] && $checks < 2000) {
        expect(Tenants::within($this->workspace, fn () => app(CheckBalances::class)->handle()))->toBe([]);
        $checks++;
    }
    // A deadlock would be an error of the process and not an answer.
    $answers = array_merge(...array_map($this->answers, $others));
    expect($checks)->toBeGreaterThan(3)->and(count(array_keys($answers, 'ok', true)))->toBeGreaterThan(60);
});

it('repairs to the right balance while others move it', function () {
    Tenants::within($this->workspace, fn () => DB::table('accounts')->where('id', $this->a->id)->increment('current_balance_amount', 13));
    $other = ($this->start)([['expense', $this->a->id, 7]], 400);
    $drifts = Tenants::within($this->workspace, fn () => app(CheckBalances::class)->handle(repair: true));
    expect($drifts)->toHaveCount(1)->and($drifts[0]->difference)->toBe('-13')->and(($this->answers)($other))->toBe(['ok'])->and(balanceOf($this->a))->toBe(99993);
});
