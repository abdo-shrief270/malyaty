<?php

namespace App\Modules\Accounts\Testing;

use App\Modules\Accounts\Actions\CreateAccount;
use App\Modules\Accounts\Models\Account;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;

/**
 * Test helper for every module whose rows are on an account:
 *
 *     $cash = Accounts::make($workspace);                                                  // empty, shared, of the owner
 *     $mine = Accounts::make($workspace, ['visibility' => 'private'], as: $member);
 *     $card = Accounts::make($workspace, ['type' => 'credit_card', 'currency' => 'USD'], -50000);
 */
final class Accounts
{
    /**
     * @param  array{type?: string, name?: string, currency?: string, opening_on?: string, institution?: string, last_four?: string, visibility?: string, holder_user_id?: string, include_in_safe_to_spend?: bool}  $attributes
     * @param  int  $openingBalance  in minor units of the account's currency
     */
    public static function make(Workspace $workspace, array $attributes = [], int $openingBalance = 0, ?User $as = null): Account
    {
        $data = ['type' => Account::CASH, 'name' => 'Test account', 'currency' => $workspace->base_currency, ...$attributes];

        return Tenants::within(
            $workspace,
            fn () => app(CreateAccount::class)->handle([...$data, 'opening_balance' => Money::of($openingBalance, $data['currency'])]),
            as: $as ?? $workspace->owner,
        );
    }
}
