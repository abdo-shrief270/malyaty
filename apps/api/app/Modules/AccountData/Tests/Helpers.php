<?php

use App\Modules\Accounts\Actions\ReconcileAccount;
use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Auth\Models\User;
use App\Modules\Categories\Models\Category;
use App\Modules\Contacts\Actions\CreateDue;
use App\Modules\Contacts\Actions\RecordDuePayment;
use App\Modules\Contacts\Models\Due;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

require_once __DIR__.'/../../Auth/Tests/Helpers.php';
require_once __DIR__.'/../../Contacts/Tests/Helpers.php';

function privateAccount(Workspace $workspace, User $owner, string $name = 'My savings'): Account
{
    return Accounts::make($workspace, ['visibility' => 'private', 'name' => $name, 'institution' => 'My bank', 'last_four' => '4321', 'type' => 'bank'], 100000, $owner);
}

/** A due of the workspace, half of it paid by the user from the account. */
function halfPaidDue(Workspace $workspace, Account $account, User $by): Due
{
    $contact = contactOf($workspace, 'Mona');
    $due = Tenants::within($workspace, fn () => app(CreateDue::class)->handle([
        'contact_id' => $contact->id, 'direction' => 'payable', 'title' => 'Rent', 'amount' => Money::of(50000, 'EGP'),
    ]), as: $workspace->owner);
    Tenants::within($workspace, fn () => app(RecordDuePayment::class)->handle($due, [
        'account_id' => $account->id, 'amount' => Money::of(20000, 'EGP'), 'description' => 'From my own pocket',
    ]), as: $by);

    return Tenants::within($workspace, fn () => $due->refresh());
}

/** A receipt on the transaction, uploaded by the user through the API. */
function receiptOn(TestCase $test, Workspace $workspace, User $user, Transaction $transaction, string $name = 'receipt.pdf'): void
{
    Tenants::as($test, $user, $workspace)->post('/api/v1/attachments', [
        'file' => UploadedFile::fake()->createWithContent($name, str_pad("%PDF-1.4\n", 100, 'x')),
        'attachable_type' => 'transaction', 'attachable_id' => $transaction->id, 'kind' => 'receipt',
    ], ['Accept' => 'application/json'])->assertCreated();
}

function someCategory(Workspace $workspace): Category
{
    return Tenants::within($workspace, fn () => Category::query()->where('kind', 'expense')->firstOrFail());
}

/** The user counted the account and found less in it than the app says: it corrects the balance. */
function countedLess(Workspace $workspace, Account $account, User $by, string $note): void
{
    Tenants::within($workspace, function () use ($account, $note): void {
        $account = $account->refresh();
        app(ReconcileAccount::class)->handle($account, [
            'statement_balance' => $account->current_balance->minus(Money::of(250, $account->currency)), 'app_balance' => $account->current_balance, 'note' => $note,
        ]);
    }, as: $by);
}
