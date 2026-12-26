<?php

namespace App\Modules\Accounts\Actions;

use App\Modules\Accounts\Models\Account;
use App\Modules\Entitlements\Actions\AutoEnableModules;
use App\Modules\Kernel\Tenancy\WorkspaceContext;

/**
 * Switches on what a new account calls for (docs/04-modules-and-onboarding.md §2): `multi_currency` for one in another
 * currency, `credit_cards` for a card. For whoever creates accounts, after the transaction that stored the account and
 * never inside it: switching locks the workspace's row, see AutoEnableModules.
 */
final class SwitchOnModulesForAccount
{
    public function __construct(private readonly AutoEnableModules $autoEnable, private readonly WorkspaceContext $context) {}

    /**
     * @return list<string> the keys that were switched on now, for the notice with its undo
     */
    public function handle(Account $account): array
    {
        // Everybody sees which modules are on, and the activity log says who caused it: that would tell them what kind
        // of private account the member has.
        if ($account->isPrivate()) {
            return [];
        }

        $foreign = $account->currency !== $this->context->requireWorkspace()->baseCurrency();

        // The account is stored. An error now would make the client create it again, so it is only reported.
        return rescue(fn (): array => $this->autoEnable->handle('account.created', ['type' => $account->type, 'currency' => $foreign ? 'foreign' : 'base']), []);
    }
}
