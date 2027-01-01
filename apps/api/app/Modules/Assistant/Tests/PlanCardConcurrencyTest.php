<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Assistant\Actions\PrepareAction;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Tools\SaveBudgets;
use App\Modules\Categories\Actions\DeleteCategory;
use App\Modules\Categories\Models\Category;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Goals\Actions\SaveGoal;
use App\Modules\Goals\Models\Goal;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Actions\VoidTransaction;
use App\Modules\Transactions\Support\TransactionBook;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

require_once __DIR__.'/WorkHelpers.php';
require_once __DIR__.'/../../Transactions/Tests/Helpers.php';

// As CardConcurrencyTest: the card is approved in another process, which sees only what is committed.
beforeEach(function () {
    DB::rollBack();
    working($this);
    Features::enable($this->workspace, 'budgets', 'goals');
    $this->food = categoryOf($this->workspace, 'Groceries');
    $this->rent = categoryOf($this->workspace, 'Flat');
    // Holds something, lets the card come and wait for it, then works on. Gives what became of the card.
    $this->meanwhile = function (array $action, Closure $hold, Closure $work): string {
        DB::beginTransaction();
        $process = Tenants::within($this->workspace, function () use ($hold, $work, $action) {
            $held = $hold();
            $process = Process::timeout(60)->env(['CONCURRENT_CONFIRM' => json_encode([config('database.connections.pgsql'), $this->workspace->id, $this->owner->id, $action['id']])])
                ->start([PHP_BINARY, __DIR__.'/ConcurrentConfirm.php']);
            $isWaiting = fn (): bool => DB::scalar('select exists (select 1 from pg_locks where not granted and pg_backend_pid() = any (pg_blocking_pids(pid)))');
            while (! $isWaiting() && $process->running()) {
                $process->ensureNotTimedOut();
                usleep(20_000);
            }
            expect($process->running())->toBeTrue($process->output().$process->errorOutput());
            $work($held);

            return $process;
        }, as: $this->owner);
        DB::commit();
        $result = $process->wait();
        expect($result->errorOutput())->toBe('');

        return $result->output();
    };
});

afterEach(function () {
    DB::table('workspaces')->where('id', $this->workspace->id)->delete();
    DB::table('users')->where('id', $this->owner->id)->delete();
});

it('waits for who deletes the category, and they do not wait for it', function () {
    api($this)->putJson('/api/v1/workspace/budget-mode', ['mode' => 'category_limit'])->assertOk();
    $action = proposed($this, 'save_budgets', ['budgets' => [['category_id' => $this->food->id, 'amount' => '5']]]);
    expect(($this->meanwhile)($action, fn () => Category::query()->lockForUpdate()->findOrFail($this->food->id), fn (Category $held) => app(DeleteCategory::class)->handle($held)))->toBe('assistant_action_failed');
});

it('adds to what somebody puts in an envelope while the card of another is only being prepared', function () {
    api($this)->putJson('/api/v1/workspace/budget-mode', ['mode' => 'envelope'])->assertOk();
    api($this)->putJson('/api/v1/envelopes', ['envelopes' => [['category_id' => $this->food->id, 'amount' => egp(1000)], ['category_id' => $this->rent->id, 'amount' => egp(1000)]]])->assertOk();
    $action = proposed($this, 'save_budgets', ['budgets' => [['category_id' => $this->food->id, 'add' => '5']]]);
    $tool = new SaveBudgets;
    $month = now($this->workspace->timezone)->format('Y-m');
    $prepare = fn () => app(PrepareAction::class)->handle($tool, ['month' => $month, 'budgets' => [['category_id' => $this->rent->id, 'take' => '5'], ['category_id' => $this->food->id, 'add' => '5']]], InnerApi::for($this->owner, $this->workspace));
    // A card that is prepared is taken back at once, and the other one goes on with what is saved.
    expect(($this->meanwhile)($action, fn () => DB::table('workspaces')->where('id', $this->workspace->id)->lock('for no key update')->first(), $prepare))->toBe('done')
        ->and(array_column(read($this, 'envelopes')['envelopes'], 'amount'))->toEqualCanonicalizing([egp(1500), egp(1000)]);
});

it('puts aside from a transaction that is being cancelled without a deadlock', function () {
    $goal = made($this, 'goals', ['name' => 'Car', 'target' => egp(100000)]);
    $income = Transactions::income($this->workspace, $this->cash, 50000);
    made($this, "goals/{$goal['id']}/contributions", ['amount' => egp(100), 'transaction_id' => $income->id]);
    $action = proposed($this, 'put_aside', ['goal_id' => $goal['id'], 'amount' => '1', 'transaction_id' => $income->id]);
    expect(($this->meanwhile)($action, fn () => app(TransactionBook::class)->lock([$income->id]), fn () => app(VoidTransaction::class)->handle($income, 'A slip')))->toBe('assistant_action_failed');
});

it('moves money for a goal while somebody changes that goal', function () {
    $savings = Accounts::make($this->workspace, ['name' => 'Savings', 'type' => 'bank', 'currency' => 'EGP']);
    $goal = made($this, 'goals', ['name' => 'Car', 'target' => egp(100000)]);
    $action = proposed($this, 'put_aside', ['goal_id' => $goal['id'], 'amount' => '100', 'from_account_id' => $this->cash->id, 'to_account_id' => $savings->id]);
    $row = fn (): Goal => Goal::query()->findOrFail($goal['id']);
    // The card said how much is still to save, which is another amount now: it is shown again and nothing has moved.
    expect(($this->meanwhile)($action, fn () => app(SaveGoal::class)->handle($row(), ['name' => 'New car']), fn () => app(SaveGoal::class)->handle($row(), ['target' => Money::of(200000, 'EGP')])))->toBe('assistant_action_changed')
        ->and(transactionsOf($this))->toBe(0);
});
