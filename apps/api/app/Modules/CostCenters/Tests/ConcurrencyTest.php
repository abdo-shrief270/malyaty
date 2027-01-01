<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\CostCenters\Events\AssetReminderDue;
use App\Modules\CostCenters\Models\AssetLog;
use App\Modules\Entitlements\Testing\Features;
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
    $this->actingAs($this->owner);
    Features::enable($this->workspace, 'cost_centers');
    [$this->account, $this->other] = [Accounts::make($this->workspace), Accounts::make($this->workspace)];
    [$this->car, $this->van] = [carOf($this->workspace), carOf($this->workspace, ['name' => 'Van'])];
    $this->raised = 0;
    Event::listen(AssetReminderDue::class, function () {
        $this->raised++;
    });
    $this->start = function (array $pieces, int $pause = 0): InvokedProcess {
        $process = Process::timeout(60)->env(['CONCURRENT_COST_CENTERS' => json_encode([config('database.connections.pgsql'), $this->workspace->id, $this->owner->id, $pause, $pieces])])
            ->start([PHP_BINARY, __DIR__.'/Concurrent.php']);
        $process->waitUntil(fn (string $type, string $output) => str_contains($output, 'started') || $type === 'err');

        return $process;
    };
    $this->answers = function (InvokedProcess $process): array {
        $result = $process->wait();
        expect($result->errorOutput())->toBe('');

        return json_decode(str_replace('started', '', $result->output()), true) ?? $this->fail($result->output());
    };
    $this->do = fn (array $work): string => Tenants::within($this->workspace, fn () => performCostCenters($work), as: $this->owner);
});

afterEach(function () {
    Transactions::assertBalanced($this->workspace);
    // No reading goes down from one day to a later one, and nothing belongs to a cost center that is gone.
    $off = Tenants::within($this->workspace, fn () => DB::select(<<<'SQL'
        select a.id from asset_logs a join asset_logs b on b.cost_center_id = a.cost_center_id and b.logged_on > a.logged_on and b.odometer < a.odometer
        union all select l.id from asset_logs l join cost_centers c on c.id = l.cost_center_id and c.deleted_at is not null
        union all select l.id from transaction_lines l join cost_centers c on c.id = l.cost_center_id and c.deleted_at is not null
        SQL));
    expect($off)->toBe([]);
    DB::table('workspaces')->where('id', $this->workspace->id)->delete();
    DB::table('users')->where('id', $this->owner->id)->delete();
});

it('decides on what the other one left behind', function (array $first, array $second, string $answer) {
    $expense = Transactions::expense($this->workspace, $this->account);
    $ids = ['C' => $this->car->id, 'V' => $this->van->id, 'A' => $this->account->id, 'T' => $expense->id];
    $fill = fn (array $work): array => array_map(fn (mixed $word) => is_string($word) ? $ids[$word] ?? $word : $word, $work);
    $other = ($this->start)([$fill($first)], 500);
    expect(($this->do)($fill($second)))->toBe($answer)->and(($this->answers)($other)[0])->toBe('ok');
})->with([
    'a lower odometer on a later day' => [['read', 'C', '2026-01-01', 500], ['read', 'C', '2026-01-02', 499], 'validation_failed'],
    'a higher one on an earlier day' => [['read', 'C', '2026-01-02', 500], ['read', 'C', '2026-01-01', 501], 'validation_failed'],
    'of another car' => [['read', 'C', '2026-01-02', 500], ['read', 'V', '2026-01-01', 501], 'ok'],
    'one expense for two logs' => [['link', 'C', 'T'], ['link', 'C', 'T'], 'transaction_has_log'],
    'one expense for two cars' => [['link', 'C', 'T'], ['link', 'V', 'T'], 'transaction_has_log'],
    'an expense that is cancelled' => [['void', 'T'], ['link', 'C', 'T'], 'validation_failed'],
    'a log on one that is deleted' => [['drop', 'C'], ['read', 'C', '2026-01-02', 500], 'not_found'],
    'a reminder on one that is deleted' => [['drop', 'C'], ['remind', 'C'], 'not_found'],
    'an expense on one that is deleted' => [['drop', 'C'], ['pay', 'C', 'A', 5], 'validation_failed'],
    'deleting one that gets a log' => [['read', 'C', '2026-01-02', 500], ['drop', 'C'], 'cost_center_in_use'],
    'deleting one that gets an expense' => [['pay', 'C', 'A', 5], ['drop', 'C'], 'cost_center_in_use'],
    'a log on one that is archived' => [['archive', 'C'], ['read', 'C', '2026-01-02', 500], 'cost_center_is_archived'],
    'a log with an expense on one that is archived' => [['archive', 'C'], ['pay', 'C', 'A', 5], 'cost_center_is_archived'],
]);

it('moves a reminder on once when two say that it is done', function () {
    $monthly = reminderOf($this->workspace, $this->car, ['due_on' => '2026-01-01', 'repeat_months' => 1])->id;
    $once = reminderOf($this->workspace, $this->car, ['due_on' => '2026-01-01'])->id;
    $other = ($this->start)([['done', $monthly], ['done', $once]], 500);
    expect(($this->do)(['done', $monthly]))->toBe('ok')->and(($this->do)(['done', $once]))->toBe('reminder_is_done')->and(($this->answers)($other))->toBe(['ok', 'ok', 0]);
    $next = now($this->workspace->workspaceTimezone())->addMonthNoOverflow()->toDateString();
    expect(Tenants::within($this->workspace, fn () => DB::table('asset_reminders')->where('id', $monthly)->value('due_on')))->toBe($next)
        ->and(logOf($this->workspace, $monthly)->pluck('action')->all())->toBe(['asset_reminder.created', 'asset_reminder.done']);
});

it('announces once when the job runs twice at once, and not what is being done', function () {
    reminderOf($this->workspace, $this->car, ['due_on' => '2026-01-01']);
    $other = ($this->start)([['announce', null]], 500);
    expect(($this->do)(['announce', null]))->toBe('ok')->and(($this->answers)($other))->toBe(['ok', 1])->and($this->raised)->toBe(0);
    $done = reminderOf($this->workspace, $this->car, ['due_on' => '2026-01-01'])->id;
    $other = ($this->start)([['done', $done]], 500);
    expect(($this->do)(['announce', null]))->toBe('ok')->and(($this->answers)($other))->toBe(['ok', 0])->and($this->raised)->toBe(0);
});

it('never lets them wait for each other', function () {
    $cars = [$this->car->id, $this->van->id];
    $accounts = [$this->account->id, $this->other->id];
    $expenses = array_map(fn (int $number) => Transactions::expense($this->workspace, $number % 2 === 0 ? $this->account : $this->other, 100)->id, range(1, 30));
    $plan = function (int $seed) use ($cars, $accounts, $expenses): array {
        $random = new Randomizer(new Mt19937($seed));
        $pick = fn (array $from) => $from[$random->getInt(0, count($from) - 1)];

        return array_map(fn () => match ($random->getInt(0, 9)) {
            0, 1, 2 => ['pay', $pick($cars), $pick($accounts), $random->getInt(1, 60)],
            3 => ['link', $pick($cars), $pick($expenses)],
            4 => ['unlog', $pick($cars)],
            5 => ['correct', $pick($cars), $random->getInt(1, 300)],
            6 => ['read', $pick($cars), '2026-01-0'.$random->getInt(1, 9), $random->getInt(1, 300)],
            7 => ['bulk', array_values(array_unique([$pick($expenses), $pick($expenses), $pick($expenses)]))],
            8 => $random->getInt(0, 2) === 0 ? [$pick(['hide', 'share']), $pick($accounts)] : ['amount', $pick($expenses), $random->getInt(50, 150)],
            9 => $random->getInt(0, 1) === 0 ? ['drop', $pick($cars)] : ['expense', $pick($accounts), 5],
        }, range(1, 50));
    };
    $others = array_map(fn (int $seed) => ($this->start)($plan($seed)), range(1, 4));
    // A deadlock would be an error of the process and not an answer.
    $answers = array_merge(...array_map($this->answers, $others));
    expect(count(array_keys($answers, 'ok', true)))->toBeGreaterThan(60)->and(Tenants::within($this->workspace, fn () => AssetLog::query()->count()))->toBeGreaterThan(10);
});
