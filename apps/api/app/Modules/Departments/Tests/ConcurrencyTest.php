<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Random\Engine\Mt19937;
use Random\Randomizer;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/../../Branches/Tests/Helpers.php';
require_once __DIR__.'/Concurrent.php';

// Branches and departments at the same time. Real processes with real connections, as in ConcurrencyTest of Transactions.
beforeEach(function () {
    DB::rollBack();
    Queue::fake();
    $this->workspace = Tenants::workspace(attributes: ['type' => 'business', 'base_currency' => 'EGP']);
    $this->owner = $this->workspace->owner;
    $this->actingAs($this->owner);
    Features::enable($this->workspace, 'branches', 'departments');
    [$this->account, $this->other] = [Accounts::make($this->workspace), Accounts::make($this->workspace)];
    $this->branches = [companyBranch($this->workspace)->id, companyBranch($this->workspace, 'Nasr City')->id];
    $this->departments = [companyDepartment($this->workspace)->id, companyDepartment($this->workspace, 'Office')->id];
    $this->start = function (array $pieces, int $pause = 0): InvokedProcess {
        $process = Process::timeout(60)->env(['CONCURRENT_BUSINESS_UNITS' => json_encode([config('database.connections.pgsql'), $this->workspace->id, $this->owner->id, $pause, $pieces])])
            ->start([PHP_BINARY, __DIR__.'/Concurrent.php']);
        $process->waitUntil(fn (string $type, string $output) => str_contains($output, 'started') || $type === 'err');

        return $process;
    };
    $this->answers = function (InvokedProcess $process): array {
        $result = $process->wait();
        expect($result->errorOutput())->toBe('');

        return json_decode(str_replace('started', '', $result->output()), true) ?? $this->fail($result->output());
    };
    $this->do = fn (array $work): string => Tenants::within($this->workspace, fn () => performBusinessUnits($work), as: $this->owner);
});

afterEach(function () {
    Transactions::assertBalanced($this->workspace);
    // Nothing belongs to what is gone, and no part has parts.
    $off = Tenants::within($this->workspace, fn () => DB::select(<<<'SQL'
        select t.id from transactions t join branches b on b.id = t.branch_id and b.deleted_at is not null
        union all select a.id from accounts a join branches b on b.id = a.branch_id and b.deleted_at is not null
        union all select l.id from transaction_lines l join departments d on d.id = l.department_id and d.deleted_at is not null
        union all select d.id from departments d join departments p on p.id = d.parent_id and (p.deleted_at is not null or p.parent_id is not null) where d.deleted_at is null
        SQL));
    expect($off)->toBe([]);
    DB::table('workspaces')->where('id', $this->workspace->id)->delete();
    DB::table('users')->where('id', $this->owner->id)->delete();
});

it('decides on what the other one left behind', function (array $first, array $second, string $answer) {
    $ids = ['A' => $this->account->id, 'B' => $this->branches[0], 'C' => $this->branches[1], 'D' => $this->departments[0], 'E' => $this->departments[1]];
    $fill = fn (mixed $word) => match (true) {
        is_array($word) => array_map(fn (string $one) => $ids[$one], $word),
        default => is_string($word) ? $ids[$word] ?? $word : $word,
    };
    $other = ($this->start)([array_map($fill, $first)], 500);
    expect(($this->do)(array_map($fill, $second)))->toBe($answer)->and(($this->answers)($other))->toBe(['ok']);
})->with([
    'an expense in a branch that is deleted' => [['drop', 'B'], ['pay', 'A', 'B', null], 'validation_failed'],
    'deleting a branch that gets an expense' => [['pay', 'A', 'B', null], ['drop', 'B'], 'branch_in_use'],
    'an account for a branch that is deleted' => [['drop', 'B'], ['accounts', 'B', ['A']], 'not_found'],
    'deleting a branch that gets an account' => [['accounts', 'B', ['A']], ['drop', 'B'], 'branch_in_use'],
    'an account for two branches' => [['accounts', 'B', ['A']], ['accounts', 'C', ['A']], 'ok'],
    'an expense in a department that is deleted' => [['remove', 'D'], ['pay', 'A', null, 'D'], 'validation_failed'],
    'deleting a department that gets an expense' => [['pay', 'A', null, 'D'], ['remove', 'D'], 'department_in_use'],
    'two made parts of each other' => [['into', 'D', 'E'], ['into', 'E', 'D'], 'validation_failed'],
    'a part of one that becomes a part' => [['into', 'D', 'E'], ['part', 'D'], 'validation_failed'],
    'a part of one that is deleted' => [['remove', 'D'], ['part', 'D'], 'validation_failed'],
    'deleting one that gets a part' => [['part', 'D'], ['remove', 'D'], 'department_has_children'],
]);

it('leaves a branch the accounts of the last of two lists, not both', function () {
    $other = ($this->start)([['accounts', $this->branches[0], [$this->account->id]]], 500);
    expect(($this->do)(['accounts', $this->branches[0], [$this->other->id]]))->toBe('ok')->and(($this->answers)($other))->toBe(['ok'])
        ->and([$this->account->refresh()->branch_id, $this->other->refresh()->branch_id])->toBe([null, $this->branches[0]]);
});

it('never lets them wait for each other', function () {
    $accounts = [$this->account->id, $this->other->id];
    $expenses = array_map(fn (int $number) => Transactions::expense($this->workspace, $number % 2 === 0 ? $this->account : $this->other, 100)->id, range(1, 30));
    $plan = function (int $seed) use ($accounts, $expenses): array {
        $random = new Randomizer(new Mt19937($seed));
        $pick = fn (array $from) => $from[$random->getInt(0, count($from) - 1)];

        return array_map(fn () => match ($random->getInt(0, 9)) {
            0, 1, 2 => ['pay', $pick($accounts), $pick([...$this->branches, null]), $pick([...$this->departments, null]), $random->getInt(1, 60)],
            3 => ['accounts', $pick($this->branches), $random->pickArrayKeys(array_flip($accounts), $random->getInt(1, 2))],
            4 => ['close', $pick($this->branches), $random->getInt(0, 2) === 0],
            5 => ['into', ...$random->shuffleArray($this->departments)],
            6 => ['bulk', array_values(array_unique([$pick($expenses), $pick($expenses), $pick($expenses)]))],
            7 => [$pick(['hide', 'share']), $pick($accounts)],
            8 => ['transfer', ...$random->shuffleArray($accounts), 5],
            9 => $pick([['drop', $pick($this->branches)], ['remove', $pick($this->departments)], ['amount', $pick($expenses), $random->getInt(50, 150)]]),
        }, range(1, 50));
    };
    $others = array_map(fn (int $seed) => ($this->start)($plan($seed)), range(1, 4));
    // A deadlock would be an error of the process and not an answer.
    $answers = array_merge(...array_map($this->answers, $others));
    expect(count(array_keys($answers, 'ok', true)))->toBeGreaterThan(60);
});
