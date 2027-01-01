<?php

use App\Modules\Auth\Models\User;
use App\Modules\Holdings\Actions\CreateHolding;
use App\Modules\Holdings\Actions\UpdateHolding;
use App\Modules\Holdings\Actions\ValueHolding;
use App\Modules\Holdings\Models\Holding;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;

require_once __DIR__.'/../../Transactions/Tests/Helpers.php';
require_once __DIR__.'/../../Contacts/Tests/Helpers.php';
require_once __DIR__.'/../../Scheduled/Tests/Helpers.php';

/** A car worth 1,000 pounds, unless the data says otherwise. */
function holdingOf(Workspace $workspace, array $data = [], ?User $by = null): Holding
{
    $data = ['type' => 'vehicle', 'name' => 'Car', ...$data];
    $data += match ($data['type']) {
        'gold' => ['grams' => '40', 'karat' => 21],
        'certificate', 'deposit' => ['purchase_amount' => Money::of(30000000, 'EGP')],
        default => ['worth' => Money::of(100000, 'EGP')],
    };

    return Tenants::within($workspace, fn () => app(CreateHolding::class)->handle($data), as: $by ?? $workspace->owner);
}

function changeHolding(Workspace $workspace, Holding $holding, array $data, ?User $by = null): Holding
{
    return Tenants::within($workspace, fn () => app(UpdateHolding::class)->handle($holding, $data), as: $by ?? $workspace->owner);
}

function valueHolding(Workspace $workspace, Holding $holding, int $amount, string $on, ?User $by = null): void
{
    Tenants::within($workspace, fn () => app(ValueHolding::class)->handle($holding, Money::of($amount, $holding->currency), $on), as: $by ?? $workspace->owner);
}
