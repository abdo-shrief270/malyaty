<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\CreditCards\Models\CardStatement;
use App\Modules\CreditCards\Support\Cards;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Random\Engine\Mt19937;
use Random\Randomizer;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/Concurrent.php';

// Real processes with real connections, as in ConcurrencyTest of Transactions. It is a statement day, and the one of a month ago is overdue.
beforeEach(function () {
    DB::rollBack();
    Queue::fake();
    Carbon::setTestNow('2026-01-10 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    $this->owner = $this->workspace->owner;
    Features::enable($this->workspace, 'credit_cards');
    $this->bank = Accounts::make($this->workspace, ['name' => 'Bank'], 100000000);
    $this->card = cardOf($this->workspace, ['late_fee' => money(100)], owes: 1000);
    Carbon::setTestNow('2026-02-05 10:00:00');
    $this->start = function (array $pieces, int $pause = 0): InvokedProcess {
        $process = Process::timeout(60)->env(['CONCURRENT_CARDS' => json_encode([config('database.connections.pgsql'), now()->toIso8601String(), $this->workspace->id, $this->owner->id, $pause, $pieces])])
            ->start([PHP_BINARY, __DIR__.'/Concurrent.php']);
        $process->waitUntil(fn (string $type, string $output) => str_contains($output, 'started') || $type === 'err');

        return $process;
    };
    $this->answers = function (InvokedProcess $process): array {
        $result = $process->wait();
        expect($result->errorOutput())->toBe('');

        return json_decode(str_replace('started', '', $result->output()), true) ?? $this->fail($result->output());
    };
    $this->do = fn (array $work): string => Tenants::within($this->workspace, fn () => performCards($work), as: $this->owner);
});

afterEach(function () {
    Transactions::assertBalanced($this->workspace);
    DB::table('workspaces')->where('id', $this->workspace->id)->delete();
    DB::table('users')->where('id', $this->owner->id)->delete();
});

it('closes and pays one after the other', function (array $first, array $second, string $answer, array $settled, int $transactions) {
    $statement = Tenants::within($this->workspace, fn () => CardStatement::query()->sole());
    $ids = ['W' => $this->workspace->id, 'C' => $this->card->id, 'B' => $this->bank->id, 'S' => $statement->id];
    $fill = fn (array $work): array => array_map(fn (mixed $word) => $ids[$word] ?? $word, $work);

    $other = ($this->start)([$fill($first)], 500);
    expect(($this->do)($fill($second)))->toBe($answer)->and(($this->answers)($other))->toBe(['ok']);
    $statements = Tenants::within($this->workspace, fn () => CardStatement::query()->orderBy('period_end_on')->pluck('settled_balance_amount', 'period_end_on')->all());
    expect($statements)->toBe($settled)->and(Tenants::within($this->workspace, fn () => Transaction::query()->count()))->toBe($transactions);
})->with([
    // The job waited, and sees the payment.
    'closing while it is paid' => [['transfer', 'B', 'C', 1000], ['day', 'W'], 'ok', ['2026-01-05' => 1000, '2026-02-05' => null], 2],
    // The payment waited. Nothing is remembered until its own job, and what people read is right already.
    'paying while it is closed' => [['day', 'W'], ['transfer', 'B', 'C', 1000], 'ok', ['2026-01-05' => null, '2026-02-05' => null], 2],
    'two jobs' => [['day', 'W'], ['day', 'W'], 'ok', ['2026-01-05' => null, '2026-02-05' => null], 0],
    'other settings while it is closed' => [['day', 'W'], ['terms', 'C', 5000, 20], 'ok', ['2026-01-05' => null, '2026-02-05' => null], 0],
    'closing while the settings change' => [['terms', 'C', 5000, 20], ['day', 'W'], 'ok', ['2026-01-05' => null, '2026-01-20' => null], 0],
    'one fee twice' => [['fee', 'C', 'S'], ['fee', 'C', 'S'], 'suggestion_gone', ['2026-01-05' => null], 1],
    'hiding it while it is closed' => [['day', 'W'], ['hide', 'C'], 'ok', ['2026-01-05' => null, '2026-02-05' => null], 0],
]);

it('reads a payment in all of a card or in nothing of it', function () {
    $other = ($this->start)(array_fill(0, 40, ['transfer', $this->bank->id, $this->card->id, 10]));
    for ($read = 0; $read < 60; $read++) {
        $card = Tenants::within($this->workspace, fn () => app(Cards::class)->one($this->card));
        expect($card->toPay()?->left)->toBe($card->used()->amount);
    }
    expect(array_unique(($this->answers)($other)))->toBe(['ok'])->and(balanceOf($this->card))->toBe(-600);
});

it('never lets them wait for each other', function () {
    $second = cardOf($this->workspace, owes: 5000);
    $cards = [$this->card->id, $second->id];
    $entries = [];
    foreach (range(1, 24) as $n) {
        $entries[] = Transactions::transfer($this->workspace, $this->bank, $n % 2 ? $this->card : $second, 50, ['occurred_on' => '2026-01-'.(10 + $n % 9)])[1]->id;
    }
    $plan = function (int $seed) use ($cards, $entries): array {
        $random = new Randomizer(new Mt19937($seed));
        $pick = fn (array $from) => $from[$random->getInt(0, count($from) - 1)];

        return array_map(fn () => match ($random->getInt(0, 7)) {
            0, 1 => ['transfer', $this->bank->id, $pick($cards), $random->getInt(1, 90)],
            2 => ['transfer', $pick($cards), $pick($cards), 5],
            3 => ['bulk', array_values(array_unique([$pick($entries), $pick($entries), $pick($entries)]))],
            4 => ['day', $this->workspace->id],
            5 => ['terms', $pick($cards), $random->getInt(1, 9000), $random->getInt(1, 31)],
            6 => ['remember', $pick($cards)],
            7 => [$pick(['hide', 'share']), $pick($cards)],
        }, range(1, 60));
    };
    $others = array_map(fn (int $seed) => ($this->start)($plan($seed)), range(1, 4));
    // A deadlock would be an error of the process and not an answer.
    $answers = array_merge(...array_map($this->answers, $others));
    expect(count(array_keys($answers, 'ok', true)))->toBeGreaterThan(100);
});
