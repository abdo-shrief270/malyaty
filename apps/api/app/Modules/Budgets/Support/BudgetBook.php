<?php

namespace App\Modules\Budgets\Support;

use App\Modules\Budgets\Models\BudgetModeChange;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\Workspace;

/** What everything in this module has in common: the turn, the current month, and which mode holds in a month. */
final class BudgetBook
{
    public function __construct(private readonly WorkspaceContext $context, private readonly ExchangeRates $rates) {}

    /**
     * One change of modes, budgets or envelopes at a time in a workspace, until the transaction ends. It is the row of the
     * workspace, which has the mode. Not `for update`: every row that is written anywhere in the workspace would wait for that.
     */
    public function takeTurn(): Workspace
    {
        return Workspace::query()->lock('for no key update')->findOrFail($this->context->requireId('Changing budgets'));
    }

    /** The current month in the workspace. */
    public function month(): string
    {
        return Month::of($this->rates->today());
    }

    public function modeIn(string $month): HeldMode
    {
        $change = BudgetModeChange::query()->where('starts_on', '<=', Month::first($month))->orderByDesc('starts_on')->first();

        return $change === null ? new HeldMode(HeldMode::NONE, null) : new HeldMode($change->mode, Month::of($change->starts_on));
    }

    /** `409 budget_mode` when another mode holds in the month. */
    public function require(string $mode, ?string $month = null): HeldMode
    {
        $held = $this->modeIn($month ?? $this->month());

        return $held->mode === $mode ? $held : throw Refused::conflict('budget_mode', ['mode' => $held->mode]);
    }

    public function currency(): string
    {
        return $this->context->requireWorkspace()->baseCurrency();
    }

    /** `422` on the field when it is not in the base currency. */
    public function ensureBase(Money $amount, string $field): void
    {
        if ($amount->currency !== $this->currency()) {
            throw Refused::field($field, 'other_currency');
        }
    }
}
