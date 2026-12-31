<?php

use App\Modules\Accounts\Actions\ReconcileAccount;
use App\Modules\Accounts\Models\Reconciliation;
use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

require_once __DIR__.'/../../Transactions/Tests/Helpers.php';

// Another process records entries with the real Actions of Transactions, as its ConcurrencyTest does it.
beforeEach(function () {
    DB::rollBack();
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    $this->owner = $this->workspace->owner;
    [$this->account, $this->other] = [Accounts::make($this->workspace, ['name' => 'A'], 1000), Accounts::make($this->workspace, ['name' => 'B'], 1000)];
    $this->start = function (array $pieces, int $pause = 0): InvokedProcess {
        $process = Process::timeout(60)->env(['CONCURRENT_WORK' => json_encode([config('database.connections.pgsql'), $this->workspace->id, $this->owner->id, $pause, $pieces])])
            ->start([PHP_BINARY, __DIR__.'/../../Transactions/Tests/Concurrent.php']);
        $process->waitUntil(fn (string $type, string $output) => str_contains($output, 'started') || $type === 'err');

        return $process;
    };
    $this->answers = function (InvokedProcess $process): array {
        $result = $process->wait();
        expect($result->errorOutput())->toBe('');

        return json_decode(str_replace('started', '', $result->output()), true) ?? $this->fail($result->output());
    };
    $this->reconcile = fn (int $real, int $app) => Tenants::within($this->workspace, fn () => app(ReconcileAccount::class)->handle($this->account, [
        'statement_balance' => Money::of($real, 'EGP'), 'app_balance' => Money::of($app, 'EGP'),
    ]), as: $this->owner);
});

afterEach(function () {
    Transactions::assertBalanced($this->workspace);
    DB::table('workspaces')->where('id', $this->workspace->id)->delete();
    DB::table('users')->where('id', $this->owner->id)->delete();
});

it('waits for an entry that is being recorded, and does not correct it away', function () {
    $other = ($this->start)([['expense', $this->account->id, 300]], 400);
    expect(fn () => ($this->reconcile)(700, 1000))->toThrow(function (ApiException $e) {
        expect([$e->status, $e->errorCode, $e->details])->toBe([409, 'balance_changed', ['app_balance' => money(700)]]);
    });
    expect(($this->answers)($other))->toBe(['ok'])->and(balanceOf($this->account))->toBe(700)
        ->and(Tenants::within($this->workspace, fn () => Reconciliation::query()->count()))->toBe(0);
});

it('makes an entry wait until the difference is recorded', function () {
    $other = DB::transaction(function () {
        ($this->reconcile)(900, 1000);
        $other = ($this->start)([['expense', $this->account->id, 300]]);
        usleep(400_000);
        expect($other->running())->toBeTrue();

        return $other;
    });
    expect(($this->answers)($other))->toBe(['ok'])->and(balanceOf($this->account))->toBe(600);
});

it('never waits for what waits for it', function () {
    $entries = [];
    foreach (range(1, 25) as $n) {
        array_push($entries, ['expense', $this->account->id, 1], ['transfer', $this->account->id, $this->other->id, 1], ['transfer', $this->other->id, $this->account->id, 1]);
    }
    $others = [($this->start)($entries), ($this->start)($entries)];
    $done = 0;
    do {
        $now = balanceOf($this->account);
        try {
            ($this->reconcile)($now + 1, $now);
            $done++;
        } catch (ApiException $e) {
            expect($e->errorCode)->toBe('balance_changed');
        }
    } while (array_filter($others, fn (InvokedProcess $process) => $process->running()) !== []);
    foreach ($others as $other) {
        expect(array_unique(($this->answers)($other)))->toBe(['ok']);
    }
    expect($done)->toBeGreaterThan(0)->and(balanceOf($this->account))->toBe(1000 - 50 + $done);
});
