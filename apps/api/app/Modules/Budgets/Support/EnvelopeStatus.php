<?php

namespace App\Modules\Budgets\Support;

use App\Modules\Budgets\Models\Budget;
use App\Modules\Budgets\Models\EnvelopeAllocation;
use BcMath\Number;

/**
 * Counts envelopes month by month, from the first one of the present time in the mode. At the end of every month
 *
 *     what is left in all envelopes + what was spent without one, below zero + what can be allotted = income - expenses
 *
 * over all those months. Tests/EnvelopePropertyTest.php holds it to that.
 */
final class EnvelopeStatus
{
    public function __construct(private readonly Spending $spending) {}

    /**
     * @param  HeldMode  $mode  of the month, `envelope`
     */
    public function in(string $month, HeldMode $mode, ExpenseCategories $categories): Envelopes
    {
        $since = (string) $mode->since;
        $read = $this->spending->months($since, $month);
        $rows = EnvelopeAllocation::query()->whereBetween('month_on', [Month::first($since), Month::first($month)])->orderBy('month_on')->get()
            ->groupBy(fn (EnvelopeAllocation $row): string => Month::of($row->month_on));

        $rollovers = [];
        $previous = null;
        foreach (Month::range($since, $month) as $each) {
            $allotted = [];
            foreach ($rows->get($each) ?? [] as $row) {
                $allotted[$row->category_id] = $row->allocated_amount;
                $rollovers[$row->category_id] = $row->rollover;
            }
            $spent = $without = [];
            foreach ($read->expense($each) as $categoryId => $amount) {
                $payer = Envelopes::payer((string) $categoryId, $categories->parentOf((string) $categoryId), fn (string $id): bool => isset($rollovers[$id]));
                if ($payer === null) {
                    $without[$categoryId] = $amount;
                } else {
                    $spent[$payer] = ($spent[$payer] ?? 0) + $amount;
                }
            }
            $usages = [];
            foreach (array_keys($rollovers) as $id) {
                $stays = $previous !== null && ($previous->rollovers[$id] ?? false);
                $usages[$id] = new Usage(new Number($allotted[$id] ?? 0), $stays ? $previous->usages[$id]->left() : new Number(0), $spent[$id] ?? new Number(0), Budget::DEFAULT_THRESHOLDS);
            }
            $previous = new Envelopes($usages, $rollovers, $previous === null ? new Number(0) : $previous->toAllot() + $previous->comesBack(), $without, $read, $each);
        }

        return $previous ?? new Envelopes([], [], new Number(0), [], $read, $month);
    }
}
