<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Contacts\Actions\CreateDue;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Goals\Events\GoalReached;
use App\Modules\Goals\Models\Goal;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Random\Engine\Mt19937;
use Random\Randomizer;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/Concurrent.php';
require_once __DIR__.'/../../Contacts/Tests/ConcurrentPayments.php';

// Real processes with real connections, as in ConcurrencyTest of Transactions.
beforeEach(function () {
    DB::rollBack();
    Queue::fake();
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    $this->owner = $this->workspace->owner;
    $this->actingAs($this->owner);
    Features::enable($this->workspace, 'goals');
    [$this->account, $this->empty] = [Accounts::make($this->workspace), Accounts::make($this->workspace)];
    $this->income = Transactions::income($this->workspace, $this->account, 100);
    [$this->goal, $this->other] = [goalOf($this->workspace, 100), goalOf($this->workspace, 100)];
    $this->start = function (array $pieces, int $pause = 0): InvokedProcess {
        $process = Process::timeout(60)->env(['CONCURRENT_GOALS' => json_encode([config('database.connections.pgsql'), $this->workspace->id, $this->owner->id, $pause, $pieces])])
            ->start([PHP_BINARY, __DIR__.'/Concurrent.php']);
        $process->waitUntil(fn (string $type, string $output) => str_contains($output, 'started') || $type === 'err');

        return $process;
    };
    $this->answers = function (InvokedProcess $process): array {
        $result = $process->wait();
        expect($result->errorOutput())->toBe('');

        return json_decode(str_replace('started', '', $result->output()), true) ?? $this->fail($result->output());
    };
    $this->do = fn (array $work): string => Tenants::within($this->workspace, fn () => performGoals($work), as: $this->owner);
    // The status of every goal is what a plain query says, and nothing takes more from a transaction than it has, or from both sides of a transfer.
    $this->assertAddsUp = function (): void {
        $off = Tenants::within($this->workspace, fn () => DB::select(<<<'SQL'
            select g.id from savings_goals g
            left join lateral (select coalesce(sum(c.amount), 0) as saved from goal_contributions c left join transactions t on t.id = c.transaction_id where c.goal_id = g.id and (t.id is null or t.status = 'posted')) s on true
            where g.deleted_at is null and (g.status = 'reached') <> (s.saved >= g.target_amount)
            union all
            select min(t.id) from transactions t join goal_contributions c on c.transaction_id = t.id join savings_goals g on g.id = c.goal_id and g.deleted_at is null
            where t.status = 'posted' group by coalesce(t.transfer_group_id, t.id) having sum(c.amount) > min(t.amount)
            SQL));
        expect($off)->toBe([]);
    };
});

afterEach(function () {
    Transactions::assertBalanced($this->workspace);
    ($this->assertAddsUp)();
    DB::table('workspaces')->where('id', $this->workspace->id)->delete();
    DB::table('users')->where('id', $this->owner->id)->delete();
});

it('reaches a goal once when two put in what is missing', function () {
    $raised = 0;
    Event::listen(GoalReached::class, function () use (&$raised) {
        $raised++;
    });
    $other = ($this->start)([['put', $this->goal->id, 60]], 500);
    expect(($this->do)(['put', $this->goal->id, 60]))->toBe('ok')->and(($this->answers)($other))->toBe(['ok', 0])->and($raised)->toBe(1)->and(goalState($this->workspace, $this->goal))->toBe(['reached', 120]);
    $other = ($this->start)([['put', $this->other->id, 100]], 500);
    expect(($this->do)(['put', $this->other->id, 100]))->toBe('ok')->and(($this->answers)($other))->toBe(['ok', 1])->and($raised)->toBe(1);
});

it('decides on what the other one left behind', function (array $first, array $second, string $answer) {
    [$out, $in] = Transactions::transfer($this->workspace, $this->account, $this->empty, 100);
    $ids = ['L' => $out->id, 'R' => $in->id, 'G' => $this->goal->id, 'O' => $this->other->id, 'T' => $this->income->id, 'A' => $this->account->id, 'E' => $this->empty->id];
    $fill = fn (array $work): array => array_map(fn (mixed $word) => $ids[$word] ?? $word, $work);
    $other = ($this->start)([$fill($first)], 500);
    expect(($this->do)($fill($second)))->toBe($answer)->and(($this->answers)($other)[0])->toBe('ok');
})->with([
    'two goals from one transaction' => [['put', 'G', 60, 'T'], ['put', 'O', 60, 'T'], 'validation_failed'],
    'both sides of a transfer' => [['put', 'G', 60, 'L'], ['put', 'O', 60, 'R'], 'validation_failed'],
    'less in a transfer of which the other side is used' => [['put', 'G', 60, 'L'], ['amount', 'R', 59], 'transaction_in_use'],
    'less in the transaction' => [['put', 'G', 60, 'T'], ['amount', 'T', 59], 'transaction_in_use'],
    'from one that gets less' => [['amount', 'T', 59], ['put', 'G', 60, 'T'], 'validation_failed'],
    'from one that is cancelled' => [['void', 'T'], ['put', 'G', 60, 'T'], 'validation_failed'],
    'cancelling what reaches it' => [['put', 'G', 100, 'T'], ['void', 'T'], 'ok'],
    'from one that is being hidden' => [['hide', 'A'], ['put', 'G', 60, 'T'], 'validation_failed'],
    'in an account that is being hidden' => [['hide', 'E'], ['keep', 'G', 'E'], 'validation_failed'],
    'a higher target' => [['put', 'G', 100], ['target', 'G', 101], 'ok'],
    'a goal that is deleted' => [['drop', 'G'], ['put', 'G', 5], 'not_found'],
]);

it('cancels many at once that name the same goals in another order, and that pay dues', function () {
    $due = Tenants::within($this->workspace, fn () => app(CreateDue::class)->handle([...dueData(contactOf($this->workspace)), 'amount' => Money::of(100000, 'EGP')]), as: $this->owner)->id;
    $plan = function (bool $isReversed) use ($due): array {
        // Of their own, or they would take turns at its balance already.
        $account = Accounts::make($this->workspace);
        $named = [$this->goal, $this->other, null];

        return array_map(fn () => ['bulk', array_map(function (?Goal $goal) use ($account, $due): string {
            $income = Transactions::income($this->workspace, $account, 100);
            $goal === null
                ? expect(Tenants::within($this->workspace, fn () => performPayment(['link', $due, $income->id, 100]), as: $this->owner))->toBe('ok')
                : putAside($this->workspace, $goal, 100, $income);

            return $income->id;
        }, $isReversed ? array_reverse($named) : $named)], range(1, 15));
    };
    $plans = array_map($plan, [false, true, false, true]);
    $others = array_map(fn (array $pieces) => ($this->start)($pieces), $plans);
    foreach ($others as $other) {
        expect(($this->answers)($other))->toBe([...array_fill(0, 15, 'ok'), 0]);
    }
    expect([goalState($this->workspace, $this->goal), goalState($this->workspace, $this->other)])->toBe([['active', 0], ['active', 0]]);
    assertDuesAddUp($this->workspace);
});

it('never lets them wait for each other', function () {
    $incomes = [...array_column(Transactions::transfer($this->workspace, $this->account, $this->empty, 100), 'id'), $this->income->id, ...array_map(fn () => Transactions::income($this->workspace, $this->account, 100)->id, range(1, 5))];
    $goals = [$this->goal->id, $this->other->id];
    $plan = function (int $seed) use ($incomes, $goals): array {
        $random = new Randomizer(new Mt19937($seed));
        $pick = fn (array $from) => $from[$random->getInt(0, count($from) - 1)];

        return array_map(fn () => match ($random->getInt(0, 9)) {
            0, 1, 2, 3 => ['put', $pick($goals), $random->getInt(1, 60), $pick([null, ...$incomes])],
            4 => ['take', $pick($goals)],
            5 => ['target', $pick($goals), $random->getInt(1, 300)],
            6 => ['amount', $pick($incomes), $random->getInt(50, 150)],
            7 => $random->getInt(0, 3) === 0 ? ['bulk', array_values(array_unique([$pick($incomes), $pick($incomes)]))] : ['keep', $pick($goals), $pick([$this->account->id, $this->empty->id])],
            8 => [$pick(['hide', 'share']), $this->account->id],
            9 => ['expense', $this->account->id, 5],
        }, range(1, 50));
    };
    $others = array_map(fn (int $seed) => ($this->start)($plan($seed)), range(1, 4));
    // A deadlock would be an error of the process and not an answer.
    $answers = array_merge(...array_map($this->answers, $others));
    expect(count(array_keys($answers, 'ok', true)))->toBeGreaterThan(60);
});
