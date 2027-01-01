<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Kernel\Money\Money;
use App\Modules\Scheduled\Actions\CreateScheduledItem;
use App\Modules\Scheduled\Models\ScheduledOccurrence;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Support\Facades\DB;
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
    [$this->a, $this->b] = [Accounts::make($this->workspace, ['name' => 'A'], 100000000), Accounts::make($this->workspace, ['name' => 'B'], 100000000)];
    $this->start = function (array $pieces, int $pause = 0): InvokedProcess {
        $process = Process::timeout(60)->env(['CONCURRENT_SCHEDULED' => json_encode([config('database.connections.pgsql'), $this->workspace->id, $this->owner->id, $pause, $pieces])])
            ->start([PHP_BINARY, __DIR__.'/Concurrent.php']);
        $process->waitUntil(fn (string $type, string $output) => str_contains($output, 'started') || $type === 'err');

        return $process;
    };
    $this->answers = function (InvokedProcess $process): array {
        $result = $process->wait();
        expect($result->errorOutput())->toBe('');

        return json_decode(str_replace('started', '', $result->output()), true) ?? $this->fail($result->output());
    };
    $this->do = fn (array $work): string => Tenants::within($this->workspace, fn () => performScheduled($work), as: $this->owner);
    $this->daily = fn ($account, string $mode) => repeatingItem($this->workspace, $account, ['posting_mode' => $mode, 'schedule' => ['frequency' => 'custom', 'starts_on' => now('Africa/Cairo')->toDateString(), 'total_occurrences' => 9]]);
});

afterEach(function () {
    Transactions::assertBalanced($this->workspace);
    assertScheduleAddsUp($this->workspace);
    DB::table('workspaces')->where('id', $this->workspace->id)->delete();
    DB::table('users')->where('id', $this->owner->id)->delete();
});

it('records one occurrence once, whoever comes first', function (array $first, array $second, string $answer, array $entries) {
    $item = ($this->daily)($this->a, 'confirm');
    $day = Tenants::within($this->workspace, fn () => ScheduledOccurrence::query()->orderBy('due_on')->firstOrFail());
    $isWaiting = in_array('T', [...$first, ...$second], true);
    if ($isWaiting) {
        expect(($this->do)(['record', $day->id]))->toBe('ok');
    }
    $ids = ['D' => $day->id, 'I' => $item->id, 'W' => $this->workspace->id, 'A' => $this->a->id, 'T' => $isWaiting ? occurrenceOf($this->workspace, $item, $day->due_on)->transaction_id : null];
    $fill = fn (array $work): array => array_map(fn (mixed $word) => $ids[$word] ?? $word, $work);

    $other = ($this->start)([$fill($first)], 500);
    expect(($this->do)($fill($second)))->toBe($answer)->and(($this->answers)($other))->toBe(['ok']);
    expect(Tenants::within($this->workspace, fn () => Transaction::query()->orderBy('id')->pluck('status')->all()))->toBe($entries);
})->with([
    'confirming twice' => [['confirm', 'D'], ['confirm', 'D'], 'occurrence_changed', ['posted']],
    'confirming what the job records' => [['record', 'D'], ['confirm', 'D'], 'occurrence_changed', ['pending']],
    'the job after confirming' => [['confirm', 'D'], ['record', 'D'], 'occurrence_changed', ['posted']],
    'two jobs' => [['record', 'D'], ['record', 'D'], 'occurrence_changed', ['pending']],
    'skipping what the job records' => [['record', 'D'], ['skip', 'D'], 'occurrence_changed', ['pending']],
    'confirming what is skipped' => [['skip', 'D'], ['confirm', 'D'], 'occurrence_changed', []],
    'confirming what changes its price' => [['price', 'I', 5], ['confirm', 'D'], 'occurrence_changed', []],
    'changing the price of what is confirmed' => [['confirm', 'D'], ['price', 'I', 5], 'scheduled_item_changed', ['posted']],
    'confirming what is deleted' => [['forget', 'I'], ['confirm', 'D'], 'occurrence_changed', []],
    'deleting what the job records' => [['record', 'D'], ['forget', 'I'], 'scheduled_item_changed', ['pending']],
    'skipping what is posted at the transactions' => [['post', 'T'], ['skip', 'D'], 'occurrence_changed', ['posted']],
    'posting what is skipped' => [['skip', 'D', 'T'], ['post', 'T'], 'transaction_is_void', ['void']],
    'confirming what is posted at the transactions' => [['post', 'T'], ['confirm', 'D'], 'transaction_wrong_status', ['posted']],
    'hiding the account of what is confirmed' => [['confirm', 'D'], ['hide', 'A'], 'ok', ['posted']],
    'confirming in an account that is being hidden' => [['hide', 'A'], ['confirm', 'D'], 'ok', ['posted']],
]);

it('pays a loan off once, whatever else is done with it', function (array $first, array $second, string $answer, array $entries) {
    $today = now('Africa/Cairo')->toDateString();
    $loan = Tenants::within($this->workspace, fn () => app(CreateScheduledItem::class)->handle(['kind' => 'loan', 'title' => 'Loan', 'account_id' => $this->a->id,
        'loan' => ['principal' => Money::of(100000, 'EGP'), 'annual_rate' => '12', 'method' => 'reducing'], 'schedule' => ['frequency' => 'custom', 'starts_on' => $today, 'total_occurrences' => 3]]), as: $this->owner);
    // The first one waits to be confirmed, the second one has nothing yet.
    [$day, $later] = Tenants::within($this->workspace, fn () => ScheduledOccurrence::query()->orderBy('due_on')->get()->all());
    expect(($this->do)(['record', $day->id]))->toBe('ok');
    $ids = ['D' => $day->id, 'L' => $later->id, 'I' => $loan->id, 'A' => $this->a->id, 'T' => occurrenceOf($this->workspace, $loan, $today)->transaction_id, 'W' => $this->workspace->id];
    $fill = fn (array $work): array => array_map(fn (mixed $word) => $ids[$word] ?? $word, $work);

    $other = ($this->start)([$fill($first)], 500);
    expect(($this->do)($fill($second)))->toBe($answer)->and(($this->answers)($other))->toBe(['ok']);
    expect(Tenants::within($this->workspace, fn () => Transaction::query()->orderBy('id')->get()->map(fn (Transaction $one) => [$one->status, $one->amount->amount])->all()))->toBe($entries);
})->with([
    'settling twice' => [['settle', 'I'], ['settle', 'I'], 'occurrence_changed', [['void', 33355], ['posted', 100000]]],
    'settling while the first is confirmed' => [['confirm', 'D'], ['settle', 'I'], 'occurrence_changed', [['posted', 33355]]],
    'confirming while it is settled' => [['settle', 'I'], ['confirm', 'D'], 'transaction_is_void', [['void', 33355], ['posted', 100000]]],
    'settling while a later one is paid' => [['confirm', 'L'], ['settle', 'I'], 'occurrence_changed', [['pending', 33355], ['posted', 33355]]],
    'paying a later one while it is settled' => [['settle', 'I'], ['confirm', 'L'], 'occurrence_changed', [['void', 33355], ['posted', 100000]]],
    'settling while one is skipped' => [['skip', 'L'], ['settle', 'I'], 'occurrence_changed', [['pending', 33355]]],
    'skipping while it is settled' => [['settle', 'I'], ['skip', 'L'], 'occurrence_changed', [['void', 33355], ['posted', 100000]]],
    'settling what is posted at the transactions' => [['post', 'T'], ['settle', 'I'], 'occurrence_changed', [['posted', 33355]]],
    'the job while it is settled' => [['settle', 'I'], ['record', 'L'], 'occurrence_changed', [['void', 33355], ['posted', 100000]]],
    'hiding the account while it is settled' => [['settle', 'I'], ['hide', 'A'], 'ok', [['void', 33355], ['posted', 100000]]],
    'deleting while it is settled' => [['settle', 'I'], ['forget', 'I'], 'transaction_is_void', [['void', 33355], ['posted', 100000]]],
]);

it('never lets them wait for each other', function () {
    $items = array_map(fn (int $n) => ($this->daily)($n % 2 ? $this->a : $this->b, $n % 3 ? 'confirm' : 'auto'), range(1, 6));
    $items[] = Tenants::within($this->workspace, fn () => app(CreateScheduledItem::class)->handle(['kind' => 'loan', 'title' => 'Loan', 'account_id' => $this->b->id,
        'loan' => ['principal' => Money::of(100000, 'EGP'), 'annual_rate' => '12', 'method' => 'flat'], 'schedule' => ['frequency' => 'custom', 'starts_on' => now('Africa/Cairo')->toDateString(), 'total_occurrences' => 40]]), as: $this->owner);
    expect(($this->do)(['day', $this->workspace->id]))->toBe('ok');
    [$days, $entries] = Tenants::within($this->workspace, fn () => [ScheduledOccurrence::query()->pluck('id')->all(), Transaction::query()->pluck('id')->all()]);
    $plan = function (int $seed) use ($items, $days, $entries): array {
        $random = new Randomizer(new Mt19937($seed));
        $pick = fn (array $from) => $from[$random->getInt(0, count($from) - 1)];

        return array_map(fn () => match ($random->getInt(0, 9)) {
            0, 1, 2 => ['confirm', $pick($days)],
            3 => $random->getInt(0, 2) === 0 ? ['settle', $items[6]->id] : ['skip', $pick($days)],
            4 => ['price', $pick($items)->id, $random->getInt(1, 900)],
            5 => ['day', $this->workspace->id],
            6 => ['bulk', array_values(array_unique([$pick($entries), $pick($entries), $pick($entries)]))],
            7 => [$pick(['hide', 'share']), $this->a->id],
            8 => ['record', $pick($days)],
            9 => $random->getInt(0, 9) === 0 ? ['forget', $pick($items)->id] : ['post', $pick($entries)],
        }, range(1, 50));
    };
    $others = array_map(fn (int $seed) => ($this->start)($plan($seed)), range(1, 4));
    // A deadlock would be an error of the process and not an answer.
    $answers = array_merge(...array_map($this->answers, $others));
    expect(count(array_keys($answers, 'ok', true)))->toBeGreaterThan(40);
});
