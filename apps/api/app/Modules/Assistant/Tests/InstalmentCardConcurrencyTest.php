<?php

use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Assistant\Actions\PrepareAction;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Toolbox;
use App\Modules\CreditCards\Actions\SaveCard;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Money\Money;
use App\Modules\Scheduled\Actions\ConfirmOccurrence;
use App\Modules\Scheduled\Models\ScheduledOccurrence;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Actions\VoidTransaction;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

require_once __DIR__.'/WorkHelpers.php';

// As in CardConcurrencyTest: the card is approved in another process, which sees only what is committed.
beforeEach(function () {
    DB::rollBack();
    chatting($this);
    Features::enable($this->workspace, 'scheduled', 'credit_cards');
    $visa = Accounts::make($this->workspace, ['type' => 'credit_card', 'name' => 'Visa', 'currency' => 'EGP', 'opening_on' => now()->subMonths(3)->toDateString()], -200000);
    api($this)->putJson("/api/v1/accounts/{$visa->id}/card", ['limit' => egp(5000000), 'statement_day' => 5, 'due_day' => 25])->assertOk();
    $loan = made($this, 'scheduled-items', ['kind' => 'loan', 'title' => 'Car loan', 'account_id' => $this->cash->id, 'loan' => ['principal' => egp(10000), 'annual_rate' => '12', 'method' => 'reducing'],
        'schedule' => ['frequency' => 'monthly', 'starts_on' => now()->addDays(3)->toDateString(), 'total_occurrences' => 3]]);
    $this->ids = [
        'CASH' => $this->cash->id, 'VISA' => $visa->id, 'LOAN' => $loan['id'], 'DAY' => read($this, "scheduled-occurrences?filter[scheduled_item_id]={$loan['id']}")[0]['id'], 'NEXT' => now()->addWeek()->toDateString(),
        'PURCHASE' => made($this, 'transactions', ['type' => 'expense', 'account_id' => $visa->id, 'amount' => egp(9000), 'description' => 'Phone'])['id'],
    ];
});

afterEach(function () {
    DB::table('workspaces')->where('id', $this->workspace->id)->delete();
    DB::table('users')->where('id', $this->owner->id)->delete();
});

/** One who holds an account, as everybody who moves its money does first, and then does this. */
function whileHolding(string $account, Closure $then): array
{
    return [fn (array $ids) => Account::query()->lockForUpdate()->findOrFail($ids[$account]), $then];
}

/** One whose own card is being prepared meanwhile: it does all of it and takes it back. */
function whilePreparing(string $account, string $tool, array $input): array
{
    return whileHolding($account, function (array $ids, object $owner, object $workspace) use ($tool, $input) {
        $writer = app(Toolbox::class)->writer($tool);
        $settled = $writer->settle(json_decode(strtr(json_encode($input), $ids), true), now()->toDateString());
        app(PrepareAction::class)->handle($writer, $settled, InnerApi::for($owner, $workspace));
    });
}

it('waits for who is at the same plan or credit card, without waiting for each other', function (string $tool, array $card, array $other, string $answer, ?Closure $afterwards = null) {
    $action = proposed($this, $tool, json_decode(strtr(json_encode($card), $this->ids), true));
    [$hold, $then] = $other;

    DB::beginTransaction();
    $process = Tenants::within($this->workspace, function () use ($hold, $then, $action) {
        $hold($this->ids);
        $process = Process::timeout(60)->env(['CONCURRENT_CONFIRM' => json_encode([config('database.connections.pgsql'), $this->workspace->id, $this->owner->id, $action['id']])])
            ->start([PHP_BINARY, __DIR__.'/ConcurrentConfirm.php']);
        $isWaiting = fn (): bool => DB::scalar('select exists (select 1 from pg_locks where not granted and pg_backend_pid() = any (pg_blocking_pids(pid)))');
        while (! $isWaiting() && $process->running()) {
            $process->ensureNotTimedOut();
            usleep(20_000);
        }
        expect($process->running())->toBeTrue($process->output().$process->errorOutput());
        $then($this->ids, $this->owner, $this->workspace);

        return $process;
    }, as: $this->owner);
    DB::commit();

    $result = $process->wait();
    expect($result->errorOutput())->toBe('')->and($result->output())->toBe($answer);
    $afterwards?->call($this);
})->with([
    'a payment that somebody else records' => [
        'settle_scheduled', ['day_id' => 'DAY'],
        whileHolding('CASH', fn (array $ids) => app(ConfirmOccurrence::class)->handle(ScheduledOccurrence::query()->findOrFail($ids['DAY']))),
        'assistant_action_failed',
    ],
    'a payment while somebody prepares to pay all that is left' => [
        'settle_scheduled', ['day_id' => 'DAY'],
        whilePreparing('CASH', 'settle_scheduled', ['plan_id' => 'LOAN']),
        'done',
    ],
    'all that is left while somebody prepares the same' => [
        'settle_scheduled', ['plan_id' => 'LOAN'],
        whilePreparing('CASH', 'settle_scheduled', ['plan_id' => 'LOAN']),
        'done',
    ],
    'all that is left while the next payment is recorded' => [
        'settle_scheduled', ['plan_id' => 'LOAN'],
        whileHolding('CASH', fn (array $ids) => app(ConfirmOccurrence::class)->handle(ScheduledOccurrence::query()->findOrFail($ids['DAY']))),
        'assistant_action_failed',
    ],
    'a plan while somebody prepares one' => [
        'save_plan', ['kind' => 'installment', 'title' => 'Fridge', 'account_id' => 'CASH', 'total' => '100', 'payments' => 4, 'next_on' => 'NEXT'],
        whilePreparing('CASH', 'save_plan', ['kind' => 'gameya', 'title' => 'Family', 'account_id' => 'CASH', 'amount' => '10', 'payments' => 4, 'turn' => 1, 'next_on' => 'NEXT']),
        'done',
    ],
    'instalments for a purchase that is removed' => [
        'save_plan', ['kind' => 'card_installment', 'title' => 'Phone', 'account_id' => 'VISA', 'purchase_id' => 'PURCHASE', 'payments' => 3, 'next_on' => 'NEXT'],
        whileHolding('VISA', fn (array $ids) => app(VoidTransaction::class)->handle(Transaction::query()->findOrFail($ids['PURCHASE']), 'Mistake')),
        'assistant_action_failed',
    ],
    'settings of a card while somebody changes another one' => [
        'save_credit_card', ['account_id' => 'VISA', 'monthly_interest_rate' => '3'],
        whileHolding('VISA', fn (array $ids) => app(SaveCard::class)->handle(Account::query()->findOrFail($ids['VISA']), ['limit' => Money::of(5000000, 'EGP'), 'statement_day' => 5, 'due_day' => 25, 'late_fee' => Money::of(5000, 'EGP')])),
        'done',
        function () {
            expect(read($this, "accounts/{$this->ids['VISA']}/card")['settings'])->toMatchArray(['late_fee' => egp(5000), 'monthly_interest_rate' => '3']);
        },
    ],
    'paying a card while somebody prepares its settings' => [
        'record_transfer', ['from_account_id' => 'CASH', 'to_account_id' => 'VISA', 'amount' => '10'],
        whilePreparing('VISA', 'save_credit_card', ['account_id' => 'VISA', 'due_day' => 20]),
        'done',
    ],
]);
