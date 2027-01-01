<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Budgets\Events\BudgetThresholdReached;
use App\Modules\Budgets\Models\Budget;
use App\Modules\Budgets\Models\BudgetAlert;
use App\Modules\Budgets\Models\BudgetModeChange;
use App\Modules\Budgets\Models\EnvelopeAllocation;
use App\Modules\Categories\Actions\DeleteCategory;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Http\Errors\ApiException;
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

// Real processes with real connections, as in ConcurrencyTest of Transactions.
beforeEach(function () {
    DB::rollBack();
    Queue::fake();
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    $this->owner = $this->workspace->owner;
    Features::enable($this->workspace, 'budgets');
    $this->month = now($this->workspace->timezone)->format('Y-m');
    [$this->food, $this->rent] = [categoryOf($this->workspace), categoryOf($this->workspace, 'Rent')];
    $this->start = function (array $pieces, int $pause = 0, bool $acts = true): InvokedProcess {
        $process = Process::timeout(60)->env(['CONCURRENT_BUDGETS' => json_encode([config('database.connections.pgsql'), $this->workspace->id, $acts ? $this->owner->id : null, $pause, $pieces])])
            ->start([PHP_BINARY, __DIR__.'/Concurrent.php']);
        $process->waitUntil(fn (string $type, string $output) => str_contains($output, 'started') || $type === 'err');

        return $process;
    };
    $this->answers = function (InvokedProcess $process): array {
        $result = $process->wait();
        expect($result->errorOutput())->toBe('');

        return json_decode(str_replace('started', '', $result->output()), true) ?? $this->fail($result->output());
    };
    $this->do = fn (array $work): string => Tenants::within($this->workspace, fn () => performBudgets($work), as: $this->owner);
    $this->rows = fn (string $model, array $columns) => Tenants::within($this->workspace, fn () => $model::query()->orderBy($columns[0])->get()->map(fn ($row) => array_values($row->only($columns)))->all());
});

afterEach(function () {
    Transactions::assertBalanced($this->workspace);
    DB::table('workspaces')->where('id', $this->workspace->id)->delete();
    DB::table('users')->where('id', $this->owner->id)->delete();
});

it('takes one switch of the mode after the other', function (string $first, string $second) {
    $other = ($this->start)([['mode', $first, 10]], 500);
    expect(($this->do)(['mode', $second, 20]))->toBe('ok')->and(($this->answers)($other))->toBe(['ok', 0]);
    expect(($this->rows)(BudgetModeChange::class, ['mode']))->toBe($second === 'none' ? [] : [[$second]])
        ->and($this->workspace->refresh()->budget_mode)->toBe($second)
        ->and(($this->rows)(Budget::class, ['percent']))->toBe($second === 'percentage' ? [[0], [20], [80]] : ($first === 'percentage' ? [[0], [10], [90]] : []));
})->with([['envelope', 'category_limit'], ['percentage', 'percentage'], ['percentage', 'envelope'], ['envelope', 'none']]);

it('fills an envelope once, with what came last', function () {
    ($this->do)(['mode', 'envelope']);
    $other = ($this->start)([['envelopes', $this->month, [$this->food->id => 5, $this->rent->id => 6]]], 500);
    expect(($this->do)(['envelopes', $this->month, [$this->rent->id => 60, $this->food->id => 50]]))->toBe('ok')->and(($this->answers)($other))->toBe(['ok', 0]);
    expect(($this->rows)(EnvelopeAllocation::class, ['allocated_amount']))->toBe([[50], [60]]);
});

it('refuses what the mode no longer has, and a second budget', function () {
    ($this->do)(['mode', 'category_limit']);
    $other = ($this->start)([['budget', $this->food->id, 5]], 500);
    expect(($this->do)(['budget', $this->food->id, 6]))->toBe('budget_exists')->and(($this->answers)($other))->toBe(['ok', 0]);
    $other = ($this->start)([['mode', 'envelope']], 500);
    expect(($this->do)(['limits', [$this->food->id => 7]]))->toBe('budget_mode')->and(($this->answers)($other))->toBe(['ok', 0]);
});

it('keeps a category for which a budget is being made', function () {
    ($this->do)(['mode', 'category_limit']);
    $other = ($this->start)([['budget', $this->food->id, 5]], 500);
    expect(fn () => Tenants::within($this->workspace, fn () => app(DeleteCategory::class)->handle($this->food), as: $this->owner))->toThrow(fn (ApiException $e) => expect($e->errorCode)->toBe('category_in_use'));
    expect(($this->answers)($other))->toBe(['ok', 0]);
});

it('lets others record while somebody plans', function () {
    ($this->do)(['mode', 'envelope']);
    $account = Accounts::make($this->workspace);
    $other = ($this->start)([['envelopes', $this->month, [$this->food->id => 5]], ['mode', 'none']], 2000);
    Transactions::expense($this->workspace, $account, 5, ['lines' => [['category_id' => $this->food->id]]]);
    expect($other->running())->toBeTrue()->and(($this->answers)($other))->toBe(['ok', 'ok', 0]);
});

it('raises an alert once when two look at the same moment', function () {
    ($this->do)(['mode', 'category_limit']);
    ($this->do)(['budget', $this->food->id, 100]);
    $mine = Accounts::make($this->workspace, ['visibility' => 'private']);
    Transactions::expense($this->workspace, Accounts::make($this->workspace), 85, ['lines' => [['category_id' => $this->food->id]]]);
    Transactions::expense($this->workspace, $mine, 30, ['lines' => [['category_id' => $this->food->id]]]);
    $raised = 0;
    Event::listen(BudgetThresholdReached::class, function () use (&$raised) {
        $raised++;
    });
    $look = ['alert', $this->month, $this->food->id];
    $others = [($this->start)([$look], 500, acts: false), ($this->start)([$look], acts: false)];
    expect(Tenants::within($this->workspace, fn () => performBudgets($look)))->toBe('ok');
    $counts = array_map(fn (InvokedProcess $other) => ($this->answers)($other)[1], $others);
    // 80% for everybody, and 100% for the owner.
    expect($raised + array_sum($counts))->toBe(2)->and($counts[0])->toBe(2)
        ->and(($this->rows)(BudgetAlert::class, ['threshold', 'for_user_id']))->toBe([[80, null], [100, $this->owner->id]]);
});

it('never lets them wait for each other', function () {
    [$account, $food, $rent] = [Accounts::make($this->workspace), $this->food->id, $this->rent->id];
    $entry = Transactions::expense($this->workspace, $account, 5, ['lines' => [['category_id' => $food]]]);
    $plan = function (int $seed) use ($account, $food, $rent): array {
        $random = new Randomizer(new Mt19937($seed));

        return array_map(fn () => match ($random->getInt(0, 6)) {
            0 => ['mode', 'envelope'],
            1 => ['mode', 'category_limit'],
            2 => ['mode', 'percentage', $random->getInt(0, 100)],
            3 => ['envelopes', $this->month, $seed % 2 ? [$food => 1, $rent => $seed] : [$rent => 2, $food => $seed]],
            4 => ['limits', $seed % 2 ? [$food => 1, $rent => $seed] : [$rent => 2]],
            5 => [$random->getInt(0, 1) ? 'hide' : 'share', $account->id],
            6 => ['budget', $random->getInt(0, 1) ? $food : $rent, 5],
        }, range(1, 40));
    };
    $others = array_map(fn (int $seed) => ($this->start)($plan($seed)), range(1, 4));
    // A deadlock would be an error of the process and not an answer.
    $answers = array_merge(...array_map($this->answers, $others));
    expect(count(array_keys($answers, 'ok', true)))->toBeGreaterThan(40);
});
