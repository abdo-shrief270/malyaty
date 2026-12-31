<?php

namespace App\Modules\Categories\Support;

use App\Modules\Categories\Models\Category;
use InvalidArgumentException;

/**
 * The categories the app itself records in (docs/01-architecture.md §8). A module asks for one by its key with
 * Actions\EnsureSystemCategory. The ones below are in every workspace from the start. A module that needs another
 * defines it in its service provider, and it is created the first time it is asked for:
 *
 *     $this->app->make(SystemCategories::class)->define(new SystemCategory(
 *         'claims_clearing', Category::EXPENSE, 'claims::categories.clearing', 'receipt', '#525E76'));
 */
final class SystemCategories
{
    /** The parent of the fees and interest below. */
    public const string BANK_FEES = 'bank_fees';

    public const string CARD_INTEREST = 'card_interest';

    public const string CARD_LATE_FEE = 'card_late_fee';

    public const string CARD_ANNUAL_FEE = 'card_annual_fee';

    public const string CASH_ADVANCE_FEE = 'cash_advance_fee';

    public const string LOAN_INTEREST = 'loan_interest';

    /** Reconciling an account: the account held less than the app said. */
    public const string RECONCILIATION_EXPENSE = 'reconciliation_expense';

    /** Reconciling an account: the account held more than the app said. */
    public const string RECONCILIATION_INCOME = 'reconciliation_income';

    /** @var array<string, SystemCategory> */
    private array $definitions = [];

    public function __construct()
    {
        $grey = '#525E76';
        $this->define(new SystemCategory(self::BANK_FEES, Category::EXPENSE, 'categories::defaults.bank_fees', 'landmark', $grey, 'needs'));
        foreach ([
            self::CARD_INTEREST => 'percent',
            self::CARD_LATE_FEE => 'alarm-clock',
            self::CARD_ANNUAL_FEE => 'credit-card',
            self::CASH_ADVANCE_FEE => 'banknote',
            self::LOAN_INTEREST => 'percent',
        ] as $key => $icon) {
            $this->define(new SystemCategory($key, Category::EXPENSE, 'categories::defaults.'.$key, $icon, $grey, 'needs', self::BANK_FEES));
        }
        // Money that was spent or received unnoticed belongs to no budget group.
        $this->define(new SystemCategory(self::RECONCILIATION_EXPENSE, Category::EXPENSE, 'categories::defaults.'.self::RECONCILIATION_EXPENSE, 'scale', $grey));
        $this->define(new SystemCategory(self::RECONCILIATION_INCOME, Category::INCOME, 'categories::defaults.'.self::RECONCILIATION_INCOME, 'scale', $grey));
    }

    public function define(SystemCategory $category): void
    {
        if (isset($this->definitions[$category->key])) {
            throw new InvalidArgumentException("The system category [{$category->key}] is defined already.");
        }
        $parent = $category->parent === null ? null : $this->get($category->parent);
        if ($parent !== null && ($parent->parent !== null || $parent->kind !== $category->kind || $parent->isCounted !== $category->isCounted)) {
            throw new InvalidArgumentException("The system category [{$category->key}] needs a parent of its kind that has no parent itself and counts as it does.");
        }

        $this->definitions[$category->key] = $category;
    }

    /**
     * The keys of the categories whose lines are neither income nor spending: money lent, borrowed and paid back.
     *
     * @return list<string>
     */
    public function notCounted(): array
    {
        return array_values(array_keys(array_filter($this->definitions, fn (SystemCategory $category) => ! $category->isCounted)));
    }

    /** Whether what is recorded in the category is income or spending. */
    public function counts(Category $category): bool
    {
        return $category->system_key === null || ($this->find($category->system_key)->isCounted ?? true);
    }

    public function find(string $key): ?SystemCategory
    {
        return $this->definitions[$key] ?? null;
    }

    public function get(string $key): SystemCategory
    {
        return $this->find($key) ?? throw new InvalidArgumentException("There is no system category [{$key}].");
    }
}
