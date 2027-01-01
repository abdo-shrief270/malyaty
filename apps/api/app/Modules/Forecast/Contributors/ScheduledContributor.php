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
    /** The ones that come again and again on their day. A loan that is paid back or the turn in a gam'eya is not. */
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
            ->leftJoin('contacts as contact', 'contact.id', '=', 'item.contact_id')
            ->toBase()->get([
                'scheduled_occurrences.id', 'scheduled_occurrences.due_on', 'scheduled_occurrences.amount', 'scheduled_occurrences.currency', 'item.id as item_id',
                'item.kind', 'item.direction', 'item.title', 'item.account_id', 'item.contact_id', 'contact.name as contact_name',
            ]));

        foreach ($rows as $row) {
            $isIncome = $row->direction === ScheduledItem::INFLOW;
            yield new Movement(
                plannedOn: $row->due_on,
                amount: Money::of($isIncome ? $row->amount : -$row->amount, $row->currency),
                group: self::group($row->kind, $isIncome),
                kind: $row->kind,
                record: ['scheduled_occurrence', $row->id],
                title: $row->title,
                accountId: $row->account_id,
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
            $kind === 'gameya' => Movement::GAMEYA,
            $isIncome => Movement::INCOME,
            default => Movement::BILLS,
        };
    }

    public static function isPayday(string $kind): bool
    {
        return in_array($kind, self::PAYDAYS, true);
    }
}
