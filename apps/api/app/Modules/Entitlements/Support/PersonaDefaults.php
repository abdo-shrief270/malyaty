<?php

namespace App\Modules\Entitlements\Support;

use App\Modules\Tenancy\Models\Workspace;

/**
 * What a workspace starts with because of who it is for (docs/04-modules-and-onboarding.md §4). Only a start: members arrange
 * their own navigation, home page and quick actions, and what they chose wins. It names keys of modules without depending on
 * them, and a key that is not there changes nothing. `essentials` and `business` start with the order of the manifests.
 */
final class PersonaDefaults
{
    /** Modules that are switched on when the workspace is made. */
    private const array MODULES = [
        'essentials' => ['assistant', 'scheduled', 'budgets', 'goals', 'people_ledger', 'shared_expenses', 'forecast', 'calendar', 'planning'],
        'freelancer' => ['assistant', 'scheduled', 'multi_currency', 'projects', 'invoicing', 'budgets', 'goals', 'people_ledger', 'forecast', 'calendar', 'planning'],
        'business' => ['assistant', 'scheduled', 'departments'],
    ];

    /** Navigation entries that come first. The phone app shows four of them. */
    private const array NAV = [
        'freelancer' => ['dashboard', 'transactions', 'invoices', 'projects', 'accounts', 'dues', 'contacts'],
    ];

    /** Quick actions that are left out until a member asks for them, so that there are three. */
    private const array QUICK_ACTIONS_ASIDE = [
        'essentials' => ['dues.receivable', 'goal.contribution', 'loan.create', 'shared_expense.create', 'asset_log.create'],
        'freelancer' => ['transaction.transfer', 'time.create', 'goal.contribution', 'loan.create', 'shared_expense.create', 'asset_log.create'],
        'business' => ['dues.receivable', 'goal.contribution', 'loan.create', 'asset_log.create'],
    ];

    /** @return list<string> */
    public static function modules(Workspace $workspace): array
    {
        return self::MODULES[$workspace->persona] ?? [];
    }

    /** @return list<string> */
    public static function nav(Workspace $workspace): array
    {
        return self::NAV[$workspace->persona] ?? [];
    }

    /**
     * @param  list<string>  $actions  what the member may do, in the order of the modules
     * @return list<string> what they are offered: recording money first
     */
    public static function quickActions(Workspace $workspace, array $actions): array
    {
        $aside = self::QUICK_ACTIONS_ASIDE[$workspace->persona] ?? [];
        if ($workspace->persona === 'freelancer' && in_array('invoice.create', $actions, true)) {
            $aside[] = 'dues.receivable'; // Who can write invoices asks for money that way.
        }
        $offered = array_diff($actions, $aside);
        $money = array_filter($offered, fn (string $action) => str_starts_with($action, 'transaction.'));

        return [...$money, ...array_diff($offered, $money)];
    }
}
