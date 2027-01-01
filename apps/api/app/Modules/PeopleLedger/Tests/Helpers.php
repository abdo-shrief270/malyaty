<?php

use App\Modules\Accounts\Models\Account;
use App\Modules\Auth\Models\User;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Contacts\Models\Due;
use App\Modules\Kernel\Money\Money;
use App\Modules\PeopleLedger\Actions\CreateLoan;
use App\Modules\PeopleLedger\Support\Loans;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Models\Transaction;

require_once __DIR__.'/../../Transactions/Tests/Helpers.php';

/** A loan as the Action makes it; without an account only the due. */
function loanOf(Workspace $workspace, Contact $contact, ?Account $account, int $amount = 10000, string $direction = 'lent', array $data = [], ?User $as = null): Due
{
    return Tenants::within($workspace, fn () => app(CreateLoan::class)->handle([
        'direction' => $direction, 'contact_id' => $contact->id, 'amount' => Money::of($amount, $account->currency ?? 'EGP'), 'account_id' => $account?->id, ...$data,
    ]), as: $as ?? $workspace->owner);
}

function moneyOf(Workspace $workspace, Due|string $loan): ?Transaction
{
    return Tenants::within($workspace, fn () => Transaction::query()->with(['lines.category', 'tags'])->where('source_ref', Loans::reference($loan instanceof Due ? $loan->id : $loan))->first());
}
