<?php

namespace App\Modules\Budgets\Actions;

use App\Modules\Budgets\Models\EnvelopeAllocation;
use App\Modules\Budgets\Support\BudgetBook;
use App\Modules\Budgets\Support\HeldMode;
use App\Modules\Budgets\Support\Month;
use App\Modules\Budgets\Support\Refused;
use App\Modules\Categories\Models\Category;
use App\Modules\Categories\Support\EntryCategories;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Money\Money;
use Illuminate\Support\Facades\DB;

/** Puts money in the envelopes of some categories in one month, all of them or none. */
final class SaveEnvelopes
{
    public function __construct(private readonly BudgetBook $book, private readonly EntryCategories $categories, private readonly ActivityLogger $activity) {}

    /**
     * @param  array<string, array{amount: Money|null, rollover?: bool}>  $envelopes  by category, in the order they were sent. Null takes back what was said for this month
     */
    public function handle(string $month, array $envelopes): void
    {
        DB::transaction(function () use ($month, $envelopes): void {
            $workspace = $this->book->takeTurn();
            $since = (string) $this->book->require(HeldMode::ENVELOPES)->since;
            if ($month < $since) {
                throw Refused::field('month', 'before_envelopes');
            }

            // The last row by category says whether what is left stays, and which archived categories have an envelope already.
            $known = EnvelopeAllocation::query()->whereBetween('month_on', [Month::first($since), Month::first($month)])->orderBy('month_on')->get()->keyBy('category_id');
            $ids = [];
            foreach (array_keys($envelopes) as $index => $id) {
                $ids["envelopes.{$index}.category_id"] = $id;
                if ($envelopes[$id]['amount'] !== null) {
                    $this->book->ensureBase($envelopes[$id]['amount'], "envelopes.{$index}.amount");
                }
            }
            $this->categories->many($ids, Category::EXPENSE, array_map(strval(...), $known->keys()->all()), countedOnly: true);

            $changes = [];
            foreach ($envelopes as $id => $envelope) {
                $last = $known->get($id);
                $row = $last?->month_on === Month::first($month) ? $last : null;
                $old = $row?->only(['allocated_amount', 'rollover']);
                $new = $envelope['amount'] === null ? null : ['allocated_amount' => $envelope['amount']->amount, 'rollover' => $envelope['rollover'] ?? $last->rollover ?? false];
                if ($old === $new) {
                    continue;
                }
                if ($new === null) {
                    /** @var EnvelopeAllocation $row there was something, or nothing would change */
                    $row->delete();
                } else {
                    EnvelopeAllocation::query()->updateOrCreate(['month_on' => Month::first($month), 'category_id' => $id], $new);
                }
                $changes[$id] = ['old' => $old, 'new' => $new];
            }
            if ($changes !== []) {
                $this->activity->record('envelopes.updated', $workspace, ['month' => $month, 'categories' => $changes]);
            }
        });
    }
}
