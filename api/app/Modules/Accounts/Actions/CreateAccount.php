<?php

namespace App\Modules\Accounts\Actions;

use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Support\AccountRules;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\WorkspaceMember;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Adds an account of the acting member. Call Actions\SwitchOnModulesForAccount afterwards, once the outermost
 * transaction has ended.
 */
final class CreateAccount
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly ExchangeRates $rates,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @param  array{type: string, name: string, currency: string, opening_balance?: Money, opening_on?: string|null, institution?: string|null, last_four?: string|null, visibility?: string, holder_user_id?: string|null, include_in_safe_to_spend?: bool}  $data
     */
    public function handle(array $data): Account
    {
        $userId = $this->context->userId();
        $type = $data['type'];
        $private = ($data['visibility'] ?? Account::VISIBILITY_WORKSPACE) === Account::VISIBILITY_PRIVATE;
        $balance = $data['opening_balance'] ?? Money::zero($data['currency']);
        AccountRules::checkOpeningBalance($balance, $data['currency'], $type);
        if ($private && $userId === null) {
            throw new LogicException('A private account needs an acting member to belong to.');
        }

        return DB::transaction(function () use ($data, $userId, $type, $private, $balance): Account {
            $this->checkCustody($type, $data['holder_user_id'] ?? null, $private);

            $account = Account::query()->create([
                'type' => $type,
                'name' => $data['name'],
                'opening_balance' => $balance,
                'current_balance' => $balance,
                'opening_on' => $data['opening_on'] ?? $this->rates->today(),
                'institution' => $data['institution'] ?? null,
                'last_four' => $data['last_four'] ?? null,
                'visibility' => $private ? Account::VISIBILITY_PRIVATE : Account::VISIBILITY_WORKSPACE,
                'owner_user_id' => $private ? $userId : null,
                'holder_user_id' => $data['holder_user_id'] ?? null,
                'include_in_safe_to_spend' => $data['include_in_safe_to_spend'] ?? in_array($type, Account::SPENDABLE, true),
                // After what this member sees. The highest position of all would tell them about private accounts.
                'sort' => min((int) Account::query()->visibleTo((string) $userId)->max('sort') + 1, Account::MAX_SORT),
                'created_by' => $userId,
            ]);
            $this->activity->record('account.created', $account, [
                'type' => $type,
                'name' => $account->name,
                'opening_balance_amount' => $balance->amount,
                'currency' => $balance->currency,
            ]);

            return $account;
        });
    }

    private function checkCustody(string $type, ?string $holderId, bool $private): void
    {
        if ($type !== Account::CUSTODY) {
            if ($holderId !== null) {
                throw AccountRules::invalid('holder_user_id', 'holder_of_custody_only');
            }

            return;
        }
        if ($this->context->requireWorkspace()->workspaceType() !== 'business') {
            throw AccountRules::invalid('type', 'custody_in_business_only');
        }
        if ($private) {
            throw AccountRules::invalid('visibility', 'custody_is_shared');
        }
        // Held until the custody is stored, so nobody is suspended or removed in between.
        if ($holderId === null || ! WorkspaceMember::query()->where('user_id', $holderId)->where('status', WorkspaceMember::ACTIVE)->sharedLock()->exists()) {
            throw AccountRules::invalid('holder_user_id', 'holder_not_a_member');
        }
    }
}
