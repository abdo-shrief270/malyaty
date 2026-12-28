<?php

namespace App\Modules\Accounts;

use App\Modules\Accounts\Models\Reconciliation;
use App\Modules\Accounts\Support\AccountUsage;
use App\Modules\Transactions\Support\TransactionHold;
use App\Modules\Transactions\Support\TransactionHolds;
use Illuminate\Support\ServiceProvider;

final class AccountsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Other modules add to it from their own providers.
        $this->app->singleton(AccountUsage::class);
    }

    public function boot(): void
    {
        // The history of an account goes nowhere without it. One that found no difference moved nothing, so nothing else
        // would speak up for the account.
        $this->app->make(AccountUsage::class)->register('accounts', fn (string $id): bool => Reconciliation::query()->where('account_id', $id)->exists());

        // An adjustment is the difference between two balances on a day, and says nothing with another amount or day.
        $this->app->make(TransactionHolds::class)->register('accounts', fn (array $ids): array => array_fill_keys(
            Reconciliation::query()->whereIn('adjustment_transaction_id', $ids)->pluck('adjustment_transaction_id')->all(),
            new TransactionHold(__('accounts::errors.adjustment_stays'), allows: [TransactionHold::DETAILS, TransactionHold::POST, TransactionHold::VOID]),
        ));
    }
}
