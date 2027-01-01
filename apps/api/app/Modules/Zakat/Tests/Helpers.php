<?php

use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Auth\Models\User;
use App\Modules\Contacts\Actions\CreateDue;
use App\Modules\Contacts\Models\Due;
use App\Modules\Holdings\Testing\Metals;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Zakat\Actions\CalculateZakat;
use App\Modules\Zakat\Actions\PayZakat;
use App\Modules\Zakat\Actions\SaveZakatProfile;
use App\Modules\Zakat\Models\ZakatCalculation;

require_once __DIR__.'/../../Holdings/Tests/Helpers.php';

function dueOf(Workspace $workspace, string $direction, int $amount, array $data = []): Due
{
    return Tenants::within($workspace, fn () => app(CreateDue::class)->handle([...dueData(contactOf($workspace, 'Hany')), 'direction' => $direction, 'amount' => Money::of($amount, 'EGP'), ...$data]), as: $workspace->owner);
}

/** What the screen shows: 584,750 pounds count, and 14,618.75 of them are due. */
function wealthOfTheScreen(Workspace $workspace): void
{
    foreach ([4000000, 500000, 100000, 25000] as $balance) {
        Accounts::make($workspace, openingBalance: $balance);
    }
    Accounts::make($workspace, ['type' => 'credit_card', 'name' => 'Credit card'], -840000);
    holdingOf($workspace, ['type' => 'gold', 'name' => 'Gold']);
    holdingOf($workspace, ['type' => 'certificate', 'name' => 'Savings certificate']);
    holdingOf($workspace, ['name' => 'Car', 'worth' => Money::of(38000000, 'EGP')]);
    dueOf($workspace, 'receivable', 390000);
    dueOf($workspace, 'payable', 500000, ['title' => 'Loan from Hany', 'due_on' => '2027-03-01']);
    // In more than a year, so not owed now.
    dueOf($workspace, 'payable', 700000, ['due_on' => '2028-06-01']);
}

/** A member who has more than enough worked out their zakat and paid some of it. */
function zakatPaid(Workspace $workspace, User $by, Account $account, int $amount): ZakatCalculation
{
    Metals::own($workspace, now()->toDateString(), 1);

    return Tenants::within($workspace, function () use ($account, $amount): ZakatCalculation {
        app(SaveZakatProfile::class)->handle(['calendar' => 'gregorian', 'hawl_starts_on' => now()->subYear()->toDateString()]);

        return app(PayZakat::class)->handle(app(CalculateZakat::class)->handle(), ['account_id' => $account->id, 'amount' => Money::of($amount, $account->currency)]);
    }, as: $by);
}
