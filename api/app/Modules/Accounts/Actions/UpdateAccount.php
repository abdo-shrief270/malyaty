<?php

namespace App\Modules\Accounts\Actions;

use App\Modules\Accounts\Events\AccountVisibilityChanged;
use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Support\AccountBalances;
use App\Modules\Accounts\Support\AccountRules;
use App\Modules\Accounts\Support\AccountUsage;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Changes an account, restores it from the archive, hides it from the others or shares it with them. Whether the member
 * may do that is asked before (Policies\AccountPolicy: `update`, and `changeVisibility` for the last two).
 */
final class UpdateAccount
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly AccountUsage $usage,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @param  array{name?: string, currency?: string, opening_balance?: Money, opening_on?: string, institution?: string|null, last_four?: string|null, visibility?: string, include_in_safe_to_spend?: bool, is_archived?: false, sort?: int}  $data  only what changes
     */
    public function handle(Account $account, array $data): Account
    {
        return DB::transaction(function () use ($account, $data): Account {
            // Entries that are being recorded in it hold it with Support\EntryAccounts. Only these two wait for them.
            $waits = isset($data['currency']) || isset($data['visibility']);
            // Read again as the acting member: its owner may have made it private a moment ago.
            $account = Account::query()->visibleTo((string) $this->context->userId())
                ->lock($waits ? 'for update' : 'for no key update')
                ->findOrFail($account->id);

            $visibility = $data['visibility'] ?? $account->visibility;
            $turns = $visibility !== $account->visibility;
            if ($turns && $visibility === Account::VISIBILITY_WORKSPACE) {
                // Its place among the owner's private accounts would tell the others how many there are.
                $data['sort'] ??= AccountRules::lastPosition(null);
            }
            // An entry in the activity log is for everybody or for the owner, as the account is at that moment. So what
            // else changes is written down while the account is private: nobody reads its name from then in the log.
            if ($turns && $visibility === Account::VISIBILITY_PRIVATE) {
                $this->turn($account, $visibility);
            }
            $this->change($account, Arr::except($data, 'visibility'));
            if ($turns && $visibility === Account::VISIBILITY_WORKSPACE) {
                $this->turn($account, $visibility);
            }
            if ($turns) {
                event(new AccountVisibilityChanged($account));
            }

            return $account;
        });
    }

    private function turn(Account $account, string $visibility): void
    {
        $changes = ['visibility' => ['old' => $account->visibility, 'new' => $visibility]];
        $account->fill(['visibility' => $visibility, 'owner_user_id' => $visibility === Account::VISIBILITY_PRIVATE ? $this->context->userId() : null]);
        $this->activity->record('account.visibility_changed', $account, $changes);
        $account->save();
    }

    /**
     * @param  array{name?: string, currency?: string, opening_balance?: Money, opening_on?: string, institution?: string|null, last_four?: string|null, include_in_safe_to_spend?: bool, is_archived?: false, sort?: int}  $data
     */
    private function change(Account $account, array $data): void
    {
        $this->changeOpeningBalance($account, $data['currency'] ?? $account->currency, $data['opening_balance'] ?? null);
        $account->fill(Arr::except($data, ['currency', 'opening_balance']));

        if ($account->isDirty()) {
            $this->activity->record('account.updated', $account, ActivityLogger::changes($account));
            $account->save();
        }
    }

    private function changeOpeningBalance(Account $account, string $currency, ?Money $new): void
    {
        $old = $account->opening_balance;
        if ($currency !== $account->currency) {
            if ($this->usage->isUsed($account)) {
                throw ApiException::conflict('account_in_use', __('accounts::errors.account_currency_in_use'));
            }
            // 1000 is ten pounds and one dinar: the number alone does not say what it is in another currency.
            $new ??= $old->isZero() ? Money::zero($currency) : throw AccountRules::invalid('opening_balance', 'opening_balance_needed');
            AccountRules::checkOpeningBalance($new, $currency, $account->type);
            $account->opening_balance = $new;
            $account->current_balance = $new;
        } elseif ($new !== null) {
            AccountRules::checkOpeningBalance($new, $currency, $account->type);
            $account->opening_balance = $new;
            $account->current_balance = AccountBalances::sum($account->current_balance, (string) $new->minus($old)->amount);
        }
    }
}
