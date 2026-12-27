<?php

namespace App\Modules\Contacts\Support;

use App\Modules\Contacts\Models\Due;

/**
 * The dues of the bound workspace that still have money to move, for the forecast, safe-to-spend and the calendar
 * (docs/01-architecture.md §6, §10). Read-only.
 *
 * Dues without a date are not in it. Overdue ones have a date in the past: ask from null to get them, and decide what
 * day they count for. A payment that is recorded and waits is a transaction of its own, so its part of the due is not in
 * it. It does not check who asks: show it only to a member who holds `dues.view`.
 */
final class UpcomingDues
{
    /**
     * @param  string|null  $from  Y-m-d, included; null for everything up to `$to`
     * @param  string  $to  Y-m-d, included
     * @return list<DueMovement> in the order of their dates
     */
    public function between(?string $from, string $to): array
    {
        $query = Due::query()->withWaiting()->outstanding()->with('contact')->where('due_on', '<=', $to)->orderBy('due_on')->orderBy('id');
        if ($from !== null) {
            $query->where('due_on', '>=', $from);
        }

        return array_values($query->get()->filter(fn (Due $due) => $due->unpaid()->isPositive())->map(fn (Due $due) => DueMovement::of($due, (string) $due->due_on))->all());
    }
}
