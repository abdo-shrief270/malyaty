<?php

use App\Modules\Accounts\Models\Account;
use App\Modules\Assistant\Actions\PrepareAction;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Toolbox;
use App\Modules\Contacts\Actions\DeleteContact;
use App\Modules\Contacts\Actions\RecordDuePayment;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Contacts\Models\Due;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Money\Money;
use App\Modules\SharedExpenses\Actions\CreateSharedExpense;
use App\Modules\SharedExpenses\Actions\UpdateSharedExpense;
use App\Modules\SharedExpenses\Models\SharedExpense;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

require_once __DIR__.'/WorkHelpers.php';

// As in CardConcurrencyTest: the card is approved in another process, which sees only what is committed.
beforeEach(function () {
    DB::rollBack();
    chatting($this);
    Features::enable($this->workspace, 'people_ledger', 'shared_expenses');
    $contacts = array_map(fn (string $name): string => made($this, 'contacts', ['name' => $name, 'is_person' => true])['id'], ['AHMED' => 'Ahmed', 'MONA' => 'Mona']);
    $expense = fn (string $title): array => ['title' => $title, 'split_method' => 'equal', 'shares' => [[], ['contact_id' => $contacts['AHMED']]], 'account_id' => $this->cash->id, 'amount' => egp(9000)];
    $split = made($this, 'shared-expenses', $expense('Dinner'));
    $this->ids = [
        ...$contacts, 'CASH' => $this->cash->id, 'SPLIT' => $split['id'], 'SHARE' => $split['shares'][1]['due']['id'],
        'LOAN' => made($this, 'loans', ['direction' => 'lent', 'contact_id' => $contacts['AHMED'], 'amount' => egp(5000), 'account_id' => $this->cash->id])['id'],
        'EXPENSE' => made($this, 'transactions', ['type' => 'expense', 'account_id' => $this->cash->id, 'amount' => egp(8000), 'description' => 'Pizza'])['id'],
    ];
});

afterEach(function () {
    DB::table('workspaces')->where('id', $this->workspace->id)->delete();
    DB::table('users')->where('id', $this->owner->id)->delete();
});

/** One who holds the account, as everybody who moves money does first, and then does this. */
function holdingCash(Closure $then): array
{
    return [fn (array $ids) => Account::query()->lockForUpdate()->findOrFail($ids['CASH']), $then];
}

/** One whose own card is being prepared meanwhile: it does all of it and takes it back. */
function preparing(string $tool, array $input): array
{
    return holdingCash(function (array $ids, object $owner, object $workspace) use ($tool, $input) {
        $writer = app(Toolbox::class)->writer($tool);
        $settled = $writer->settle(json_decode(strtr(json_encode($input), $ids), true), now()->toDateString());
        app(PrepareAction::class)->handle($writer, $settled, InnerApi::for($owner, $workspace));
    });
}

it('waits for who is at the same loan or split, without waiting for each other', function (string $tool, array $card, array $other, string $answer) {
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
})->with([
    'a loan to somebody who is deleted' => [
        'save_loan', ['direction' => 'lent', 'contact_id' => 'MONA', 'amount' => '10', 'account_id' => 'CASH'],
        [fn (array $ids) => Contact::query()->lockForUpdate()->findOrFail($ids['MONA']), fn (array $ids) => app(DeleteContact::class)->handle(Contact::query()->findOrFail($ids['MONA']))],
        'assistant_action_failed',
    ],
    // Nobody has borrowed yet, so the card makes the category for it first and then waits for the account.
    'a first loan while somebody else prepares one' => [
        'save_loan', ['direction' => 'borrowed', 'contact_id' => 'MONA', 'amount' => '10', 'account_id' => 'CASH'],
        preparing('save_loan', ['direction' => 'lent', 'contact_id' => 'AHMED', 'amount' => '20', 'account_id' => 'CASH']),
        'done',
    ],
    'a loan that is cancelled while it is paid back' => [
        'delete_record', ['type' => 'loan', 'id' => 'LOAN'],
        holdingCash(fn (array $ids) => app(RecordDuePayment::class)->handle(Due::query()->findOrFail($ids['LOAN']), ['account_id' => $ids['CASH']])),
        'assistant_action_failed',
    ],
    'a loan that is paid back while somebody prepares cancelling it' => [
        'settle_due', ['due_id' => 'LOAN', 'account_id' => 'CASH'],
        preparing('delete_record', ['type' => 'loan', 'id' => 'LOAN']),
        'done',
    ],
    'an expense that somebody else splits' => [
        'split_expense', ['transaction_id' => 'EXPENSE', 'shares' => [[], ['contact_id' => 'AHMED']]],
        holdingCash(fn (array $ids) => app(CreateSharedExpense::class)->handle(['transaction_id' => $ids['EXPENSE'], 'title' => 'Pizza', 'split_method' => 'equal', 'shares' => [['contact_id' => null], ['contact_id' => $ids['MONA']]]])),
        'assistant_action_failed',
    ],
    'an expense that somebody else prepares to split' => [
        'split_expense', ['transaction_id' => 'EXPENSE', 'shares' => [[], ['contact_id' => 'AHMED']]],
        preparing('split_expense', ['transaction_id' => 'EXPENSE', 'shares' => [[], ['contact_id' => 'MONA']]]),
        'done',
    ],
    'a split that is removed while a part is paid' => [
        'delete_record', ['type' => 'shared_expense', 'id' => 'SPLIT'],
        holdingCash(fn (array $ids) => app(RecordDuePayment::class)->handle(Due::query()->findOrFail($ids['SHARE']), ['account_id' => $ids['CASH'], 'amount' => Money::of(100, 'EGP')])),
        'assistant_action_failed',
    ],
    'a part that is paid while the split changes' => [
        'settle_due', ['due_id' => 'SHARE', 'account_id' => 'CASH'],
        holdingCash(fn (array $ids) => app(UpdateSharedExpense::class)->handle(SharedExpense::query()->findOrFail($ids['SPLIT']), ['split_method' => 'exact', 'shares' => [['contact_id' => null, 'amount' => Money::of(8000, 'EGP')], ['contact_id' => $ids['AHMED'], 'amount' => Money::of(1000, 'EGP')]]])),
        'assistant_action_failed',
    ],
]);
