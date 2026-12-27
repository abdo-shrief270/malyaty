<?php

namespace App\Modules\Accounts\Actions;

use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Models\Reconciliation;
use App\Modules\Accounts\Support\AccountRules;
use App\Modules\Accounts\Support\BalanceOnDay;
use App\Modules\Categories\Support\EntryCategories;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Transactions\Actions\CreateTransaction;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Compares the balance of an account with the real one, and records the difference as a transaction, the adjustment.
 *
 * It takes the account's row `for update` first: it waits for whatever is being recorded in the account, and nothing new
 * comes in until it is done. So the balance it compares is the one it corrects. Not inside TransactionBook::together(),
 * where balances have not moved yet.
 *
 * It checks no permission. A rule can hold the adjustment back: look at its status. Until that one is posted or voided the
 * account is not compared again (`409 adjustment_pending`).
 */
final class ReconcileAccount
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly BalanceOnDay $balances,
        private readonly ExchangeRates $rates,
        private readonly EntryCategories $categories,
        private readonly CreateTransaction $create,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @param  array{statement_balance: Money, app_balance: Money, statement_on?: string, note?: string|null, category_id?: string|null, fx_typed?: array{rate: string, per: string}|null}  $data  both balances signed as `current_balance` is; `app_balance` is the one the person saw
     */
    public function handle(Account $account, array $data): Reconciliation
    {
        return DB::transaction(function () use ($account, $data): Reconciliation {
            $account = Account::query()->visibleTo((string) $this->context->userId())->lockForUpdate()->findOrFail($account->id);
            if ($account->is_archived) {
                throw ApiException::conflict('account_is_archived', __('accounts::errors.reconcile_archived'));
            }
            // Under the lock, which keeps it from being posted meanwhile. The balance does not have that difference yet, so it
            // would be found and recorded once more.
            $waiting = Reconciliation::query()->where('account_id', $account->id)->waiting()->first();
            if ($waiting !== null) {
                throw ApiException::conflict('adjustment_pending', __('accounts::errors.adjustment_pending'), ['transaction_id' => $waiting->adjustment_transaction_id]);
            }

            $real = $data['statement_balance'];
            foreach (['statement_balance', 'app_balance'] as $field) {
                if ($data[$field]->currency !== $account->currency) {
                    throw AccountRules::invalid($field, 'balance_of_other_currency', ['currency' => $account->currency]);
                }
            }
            if (! AccountRules::fits((string) $real->amount)) {
                throw AccountRules::invalid('statement_balance', 'opening_balance_too_large');
            }

            $day = $data['statement_on'] ?? $this->rates->today();
            $known = $this->balances->of($account, $day, 'statement_on');
            if (! $known->equals($data['app_balance'])) {
                throw ApiException::conflict('balance_changed', __('accounts::errors.balance_changed'), ['app_balance' => $known->toArray()]);
            }

            $difference = $real->minus($known);
            $id = Str::lower((string) Str::ulid());
            $reconciliation = Reconciliation::query()->create([
                'id' => $id,
                'account_id' => $account->id,
                'statement_on' => $day,
                'statement_balance' => $real,
                'app_balance' => $known,
                'difference' => $difference,
                'note' => $data['note'] ?? null,
                'adjustment_transaction_id' => $difference->isZero() ? null : $this->adjust($account, $difference, $day, $id, $data)->id,
                'created_by' => $this->context->userId(),
            ]);
            // Of the account: the entry is private when the account is.
            $this->activity->record('account.reconciled', $account, [
                'reconciliation_id' => $id,
                'statement_on' => $day,
                'statement_balance_amount' => $real->amount,
                'app_balance_amount' => $known->amount,
                'difference_amount' => $difference->amount,
                'currency' => $account->currency,
            ]);

            return $reconciliation;
        });
    }

    /**
     * @param  array{category_id?: string|null, fx_typed?: array{rate: string, per: string}|null}  $data
     */
    private function adjust(Account $account, Money $difference, string $day, string $id, array $data): Transaction
    {
        $type = $difference->isPositive() ? Transaction::INCOME : Transaction::EXPENSE;
        if ($difference->absolute()->amount > Transaction::MAX_AMOUNT) {
            throw AccountRules::invalid('statement_balance', 'difference_too_large');
        }
        // Here and not only with the line it goes to, so an error names the field the client sent.
        $category = isset($data['category_id']) ? $this->categories->one($data['category_id'], $type) : null;

        return $this->create->handle([
            'type' => $type,
            'account_id' => $account->id,
            'amount' => $difference->absolute(),
            'occurred_on' => $day,
            // Everybody in the workspace reads it, whatever language the one who reconciles has.
            'description' => (string) __('accounts::texts.adjustment', locale: Workspace::query()->findOrFail($account->workspace_id)->locale),
            ...($category === null ? [] : ['lines' => [['category_id' => $category->id]]]),
            ...(isset($data['fx_typed']) ? ['fx_typed' => $data['fx_typed']] : []),
            'source_ref' => self::reference($id),
        ]);
    }

    /** The `source_ref` of the adjustment. */
    public static function reference(string $reconciliationId): string
    {
        return "reconciliation:{$reconciliationId}";
    }
}
