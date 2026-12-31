<?php

namespace App\Modules\Categories\Support;

use App\Modules\Categories\Models\Category;

/**
 * The categories a new workspace starts with. One set for a person or a household, the same with work first for a
 * freelancer, and one for a small company. Names are in lang/<locale>/defaults.php under the same keys, written for each language on its own.
 *
 * The keys end up in `categories.default_key` and other modules may look for them: keep a key when its name changes.
 * A key of Support\SystemCategories stands for that system category, which brings its own looks. Icons are Lucide
 * names; the clients register the ones used here.
 */
final class DefaultCategories
{
    private const string BLUE = '#1D55E8';

    private const string CYAN = '#0E7490';

    private const string TEAL = '#0F766E';

    private const string GREEN = '#0B6B45';

    private const string AMBER = '#A16207';

    private const string BROWN = '#8A4B00';

    private const string ORANGE = '#C2410C';

    private const string RED = '#B3261E';

    private const string PINK = '#BE185D';

    private const string PURPLE = '#7C3AED';

    private const string INDIGO = '#4338CA';

    private const string GREY = '#525E76';

    /**
     * Parents by kind in the order they are shown. A child has the colour and the budget group of its parent unless
     * it names its own.
     *
     * @param  string  $workspaceType  `personal` or `business`
     * @param  string|null  $persona  a freelancer sees the categories of work first, with more of them
     * @return array<string, array<string, array{icon?: string, color: string, group?: string, children?: array<string, array{icon?: string, color?: string, group?: string}>}>>
     */
    public static function for(string $workspaceType, ?string $persona = null): array
    {
        return match (true) {
            $workspaceType === 'business' => self::business(),
            $persona === 'freelancer' => self::freelancer(),
            default => self::personal(),
        };
    }

    /**
     * @return array<string, array<string, array{icon?: string, color: string, group?: string, children?: array<string, array{icon?: string, color?: string, group?: string}>}>>
     */
    private static function freelancer(): array
    {
        $all = self::personal();
        $costs = $all[Category::EXPENSE]['freelance_costs'];
        $costs['children'] = [
            ...($costs['children'] ?? []),
            'subcontractors' => ['icon' => 'user-plus'],
            'work_space' => ['icon' => 'building'],
            'ads' => ['icon' => 'megaphone'],
        ];

        return [
            Category::EXPENSE => ['freelance_costs' => $costs] + $all[Category::EXPENSE],
            Category::INCOME => ['freelance_income' => $all[Category::INCOME]['freelance_income']] + $all[Category::INCOME],
        ];
    }

    /**
     * @return array<string, array<string, array{icon?: string, color: string, group?: string, children?: array<string, array{icon?: string, color?: string, group?: string}>}>>
     */
    private static function personal(): array
    {
        return [
            Category::EXPENSE => [
                'food' => ['icon' => 'utensils', 'color' => self::ORANGE, 'group' => 'needs', 'children' => [
                    'groceries' => ['icon' => 'shopping-cart'],
                    'restaurants' => ['icon' => 'utensils', 'group' => 'wants'],
                    'cafes' => ['icon' => 'coffee', 'group' => 'wants'],
                ]],
                'housing' => ['icon' => 'house', 'color' => self::BLUE, 'group' => 'needs', 'children' => [
                    'home_rent' => ['icon' => 'key'],
                    'home_upkeep' => ['icon' => 'wrench'],
                    'home_help' => ['icon' => 'hand-helping'],
                    'furniture' => ['icon' => 'sofa', 'group' => 'wants'],
                ]],
                'bills' => ['icon' => 'receipt', 'color' => self::CYAN, 'group' => 'needs', 'children' => [
                    'electricity' => ['icon' => 'zap'],
                    'water' => ['icon' => 'droplet'],
                    'gas' => ['icon' => 'flame'],
                    'internet' => ['icon' => 'wifi'],
                    'mobile' => ['icon' => 'smartphone'],
                ]],
                'transport' => ['icon' => 'car', 'color' => self::INDIGO, 'group' => 'needs', 'children' => [
                    'public_transport' => ['icon' => 'bus'],
                    'taxi' => ['icon' => 'map-pin'],
                    'fuel' => ['icon' => 'fuel'],
                    'car_maintenance' => ['icon' => 'wrench'],
                    'car_papers' => ['icon' => 'shield-check'],
                    'parking_fines' => ['icon' => 'parking-meter'],
                ]],
                'health' => ['icon' => 'heart-pulse', 'color' => self::RED, 'group' => 'needs', 'children' => [
                    'doctors' => ['icon' => 'stethoscope'],
                    'medicine' => ['icon' => 'pill'],
                    'insurance' => ['icon' => 'umbrella'],
                ]],
                'education' => ['icon' => 'graduation-cap', 'color' => self::PURPLE, 'group' => 'needs', 'children' => [
                    'school_fees' => ['icon' => 'school'],
                    'private_lessons' => ['icon' => 'book-open'],
                    'courses' => ['icon' => 'laptop'],
                ]],
                'family' => ['icon' => 'users', 'color' => self::PINK, 'group' => 'needs', 'children' => [
                    'children' => ['icon' => 'baby'],
                    'pocket_money' => ['icon' => 'wallet'],
                    'parents_support' => ['icon' => 'heart-handshake'],
                ]],
                'personal' => ['icon' => 'shopping-bag', 'color' => self::AMBER, 'group' => 'wants', 'children' => [
                    'clothes' => ['icon' => 'shirt'],
                    'personal_care' => ['icon' => 'scissors'],
                    'electronics' => ['icon' => 'monitor'],
                    'cigarettes' => ['icon' => 'cigarette'],
                ]],
                'leisure' => ['icon' => 'ticket', 'color' => self::TEAL, 'group' => 'wants', 'children' => [
                    'outings' => ['icon' => 'party-popper'],
                    'travel' => ['icon' => 'plane'],
                    'subscriptions' => ['icon' => 'tv'],
                    'sports' => ['icon' => 'dumbbell'],
                ]],
                'occasions' => ['icon' => 'gift', 'color' => self::PINK, 'group' => 'wants', 'children' => [
                    'ramadan_eid' => ['icon' => 'moon'],
                    'gifts' => ['icon' => 'gift'],
                ]],
                'giving' => ['icon' => 'hand-heart', 'color' => self::GREEN, 'group' => 'needs', 'children' => [
                    'zakat' => ['icon' => 'hand-coins'],
                    'charity' => ['icon' => 'hand-heart'],
                ]],
                'debts' => ['icon' => 'calendar-clock', 'color' => self::BROWN, 'group' => 'needs', 'children' => [
                    'loan_payments' => ['icon' => 'landmark'],
                    'purchase_instalments' => ['icon' => 'credit-card'],
                ]],
                'savings' => ['icon' => 'piggy-bank', 'color' => self::GREEN, 'group' => 'savings', 'children' => [
                    'gameya' => ['icon' => 'users'],
                    'gold' => ['icon' => 'gem'],
                    'certificates' => ['icon' => 'landmark'],
                ]],
                'freelance_costs' => ['icon' => 'briefcase', 'color' => self::INDIGO, 'group' => 'needs', 'children' => [
                    'work_tools' => ['icon' => 'laptop'],
                    'platform_fees' => ['icon' => 'percent'],
                ]],
                'official' => ['icon' => 'file-text', 'color' => self::GREY, 'group' => 'needs'],
                ...self::bankFees(),
                'other_expense' => ['icon' => 'ellipsis', 'color' => self::GREY, 'group' => 'wants'],
                SystemCategories::RECONCILIATION_EXPENSE => ['color' => self::GREY],
            ],
            Category::INCOME => [
                'salary' => ['icon' => 'banknote', 'color' => self::GREEN, 'children' => [
                    'bonus' => ['icon' => 'sparkles'],
                    'overtime' => ['icon' => 'clock'],
                ]],
                'freelance_income' => ['icon' => 'laptop', 'color' => self::INDIGO],
                'sales_income' => ['icon' => 'store', 'color' => self::ORANGE],
                'rent_income' => ['icon' => 'key', 'color' => self::BLUE],
                'savings_returns' => ['icon' => 'trending-up', 'color' => self::TEAL],
                'pension' => ['icon' => 'landmark', 'color' => self::CYAN],
                'family_income' => ['icon' => 'heart-handshake', 'color' => self::PINK],
                'gifts_received' => ['icon' => 'gift', 'color' => self::PURPLE],
                'gameya_payout' => ['icon' => 'users', 'color' => self::GREEN],
                'refunds' => ['icon' => 'undo-2', 'color' => self::AMBER],
                'other_income' => ['icon' => 'ellipsis', 'color' => self::GREY],
                SystemCategories::RECONCILIATION_INCOME => ['color' => self::GREY],
            ],
        ];
    }

    /**
     * @return array<string, array<string, array{icon?: string, color: string, group?: string, children?: array<string, array{icon?: string, color?: string, group?: string}>}>>
     */
    private static function business(): array
    {
        return [
            Category::EXPENSE => [
                'staff' => ['icon' => 'users', 'color' => self::BLUE, 'group' => 'needs', 'children' => [
                    'staff_salaries' => ['icon' => 'banknote'],
                    'staff_bonuses' => ['icon' => 'sparkles'],
                    'social_insurance' => ['icon' => 'shield-check'],
                    'casual_workers' => ['icon' => 'hammer'],
                ]],
                'premises' => ['icon' => 'building', 'color' => self::CYAN, 'group' => 'needs', 'children' => [
                    'premises_rent' => ['icon' => 'key'],
                    'utilities' => ['icon' => 'zap'],
                    'office_internet' => ['icon' => 'wifi'],
                    'premises_upkeep' => ['icon' => 'wrench'],
                    'hospitality' => ['icon' => 'coffee', 'group' => 'wants'],
                ]],
                'purchases' => ['icon' => 'boxes', 'color' => self::ORANGE, 'group' => 'needs', 'children' => [
                    'goods' => ['icon' => 'shopping-cart'],
                    'raw_materials' => ['icon' => 'boxes'],
                    'packaging' => ['icon' => 'package'],
                ]],
                'project_costs' => ['icon' => 'handshake', 'color' => self::PURPLE, 'group' => 'needs', 'children' => [
                    'subcontractors' => ['icon' => 'user-plus'],
                    'project_materials' => ['icon' => 'package'],
                ]],
                'delivery_transport' => ['icon' => 'truck', 'color' => self::INDIGO, 'group' => 'needs', 'children' => [
                    'shipping' => ['icon' => 'truck'],
                    'fuel' => ['icon' => 'fuel'],
                    'car_maintenance' => ['icon' => 'wrench'],
                    'travel_allowance' => ['icon' => 'map-pin'],
                ]],
                'marketing' => ['icon' => 'megaphone', 'color' => self::PINK, 'group' => 'wants', 'children' => [
                    'ads' => ['icon' => 'megaphone'],
                    'design_printing' => ['icon' => 'printer'],
                ]],
                'equipment' => ['icon' => 'monitor', 'color' => self::TEAL, 'group' => 'needs', 'children' => [
                    'devices' => ['icon' => 'monitor'],
                    'software' => ['icon' => 'app-window'],
                    'stationery' => ['icon' => 'paperclip'],
                ]],
                'professional_services' => ['icon' => 'scale', 'color' => self::AMBER, 'group' => 'needs'],
                'business_insurance' => ['icon' => 'umbrella', 'color' => self::CYAN, 'group' => 'needs'],
                'taxes_licences' => ['icon' => 'file-text', 'color' => self::RED, 'group' => 'needs', 'children' => [
                    'taxes' => ['icon' => 'calculator'],
                    'licences' => ['icon' => 'file-badge'],
                ]],
                'giving' => ['icon' => 'hand-heart', 'color' => self::GREEN, 'group' => 'needs', 'children' => [
                    'zakat' => ['icon' => 'hand-coins'],
                    'charity' => ['icon' => 'hand-heart'],
                ]],
                'debts' => ['icon' => 'calendar-clock', 'color' => self::BROWN, 'group' => 'needs', 'children' => [
                    'loan_payments' => ['icon' => 'landmark'],
                    'purchase_instalments' => ['icon' => 'credit-card'],
                ]],
                'owner_drawings' => ['icon' => 'wallet', 'color' => self::PURPLE, 'group' => 'wants'],
                ...self::bankFees(),
                'other_expense' => ['icon' => 'ellipsis', 'color' => self::GREY, 'group' => 'wants'],
                SystemCategories::RECONCILIATION_EXPENSE => ['color' => self::GREY],
            ],
            Category::INCOME => [
                'sales' => ['icon' => 'store', 'color' => self::GREEN, 'children' => [
                    'product_sales' => ['icon' => 'package'],
                    'service_sales' => ['icon' => 'wrench'],
                ]],
                'projects_income' => ['icon' => 'handshake', 'color' => self::INDIGO],
                'commissions' => ['icon' => 'percent', 'color' => self::ORANGE],
                'rent_income' => ['icon' => 'key', 'color' => self::BLUE],
                'savings_returns' => ['icon' => 'trending-up', 'color' => self::TEAL],
                'owner_funding' => ['icon' => 'wallet', 'color' => self::PURPLE],
                'refunds' => ['icon' => 'undo-2', 'color' => self::AMBER],
                'other_income' => ['icon' => 'ellipsis', 'color' => self::GREY],
                SystemCategories::RECONCILIATION_INCOME => ['color' => self::GREY],
            ],
        ];
    }

    /**
     * What a bank, a wallet or a card takes. The parent and all children but the first are system categories.
     *
     * @return array<string, array{color: string, group: string, children: array<string, array{icon?: string}>}>
     */
    private static function bankFees(): array
    {
        return [SystemCategories::BANK_FEES => ['color' => self::GREY, 'group' => 'needs', 'children' => [
            'transfer_fees' => ['icon' => 'arrow-left-right'],
            SystemCategories::CARD_INTEREST => [],
            SystemCategories::CARD_LATE_FEE => [],
            SystemCategories::CARD_ANNUAL_FEE => [],
            SystemCategories::CASH_ADVANCE_FEE => [],
            SystemCategories::LOAN_INTEREST => [],
        ]]];
    }
}
