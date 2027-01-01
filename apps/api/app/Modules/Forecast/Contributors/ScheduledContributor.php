<?php

namespace App\Modules\Forecast\Contributors;

use App\Modules\Forecast\Contracts\ForecastContributor;
use App\Modules\Forecast\Support\Movement;
use App\Modules\Forecast\Support\Window;
use App\Modules\Kernel\Money\Money;
use App\Modules\Reports\Support\ManyRows;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Scheduled\Models\ScheduledOccurrence;

/** The open days of what repeats that nothing was recorded for. */
final class ScheduledContributor implements ForecastContributor
{
    /**
     * The ones that come again and again on their day, so that the money has to last until the next. A loan that is paid back comes too, but is not what somebody
     * lives on, and the turn of a gam'eya comes once: days until it would be far too many.
     */
    private const array PAYDAYS = ['salary', 'recurring_income'];

    public function permission(): string
    {
        return 'scheduled.view';
    }

    public function movements(Window $window): iterable
    {
        // Thousands in a year, so no models.
        $rows = ManyRows::read(fn () => ScheduledOccurrence::query()->visibleTo($window->userId)->unrecorded()->expected()
            ->where('scheduled_occurrences.due_on', '<=', $window->until)
            ->join('scheduled_items as item', 'item.id', '=', 'scheduled_occurrences.scheduled_item_id')
            ->leftJoin('accounts as account', 'account.id', '=', 'item.account_id')
            ->leftJoin('contacts as contact', 'contact.id', '=', 'item.contact_id')
            ->toBase()->get([
                'scheduled_occurrences.id', 'scheduled_occurrences.due_on', 'scheduled_occurrences.amount', 'scheduled_occurrences.currency', 'item.id as item_id',
                'scheduled_occurrences.direction', 'item.kind', 'item.title', 'item.account_id', 'account.is_archived', 'account.deleted_at as account_deleted_at', 'item.contact_id', 'contact.name as contact_name',
            ]));

        foreach ($rows as $row) {
            // Of the day, not of the item: the turn of a gam'eya comes in.
            $isIncome = $row->direction === ScheduledItem::INFLOW;
            yield new Movement(
                plannedOn: $row->due_on,
                amount: Money::of($isIncome ? $row->amount : -$row->amount, $row->currency),
                group: self::group($row->kind, $isIncome),
                kind: $row->kind,
                record: ['scheduled_occurrence', $row->id],
                title: $row->title,
                // Nothing moves in an account that is closed, but the rent is still to be paid from somewhere.
                accountId: $row->is_archived === false && $row->account_deleted_at === null ? $row->account_id : null,
                contactId: $row->contact_id,
                contactName: $row->contact_name,
                itemId: $row->item_id,
                occurrenceId: $row->id,
                isEstimate: $row->kind === ScheduledItem::VARIABLE_BILL,
                isPayday: self::isPayday($row->kind),
            );
        }
    }

    public static function group(string $kind, bool $isIncome): string
    {
        return match (true) {
            $kind === ScheduledItem::GAMEYA => Movement::GAMEYA,
            in_array($kind, ScheduledItem::DEBTS, true) => Movement::LOANS,
            $isIncome => Movement::INCOME,
            default => Movement::BILLS,
        };
    }

    public static function isPayday(string $kind): bool
    {
        return in_array($kind, self::PAYDAYS, true);
    }
}
