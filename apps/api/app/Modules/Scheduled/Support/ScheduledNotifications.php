<?php

namespace App\Modules\Scheduled\Support;

use App\Modules\Auth\Models\User;
use App\Modules\Notifications\Support\Days;
use App\Modules\Notifications\Support\Name;
use App\Modules\Notifications\Support\NotificationType;
use App\Modules\Notifications\Support\Reminder;
use App\Modules\Notifications\Support\Said;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Scheduled\Models\ScheduledOccurrence;
use Illuminate\Support\Facades\Gate;

/** What is told about repeating items, always to whoever may answer them. Texts in `lang/<language>/notifications.php`. */
final class ScheduledNotifications
{
    public const string SOON = 'scheduled.soon';

    public const string DUE = 'scheduled.due';

    public const string POSTED = 'scheduled.posted';

    /**
     * @return list<NotificationType<ScheduledOccurrence>>
     */
    public static function types(): array
    {
        $type = fn (string $key, string $group, \Closure $say, \Closure $isFor, int $order, bool $push = true, ?Reminder $reminder = null): NotificationType => new NotificationType(
            key: $key,
            group: $group,
            texts: 'scheduled::notifications',
            subject: 'scheduled_occurrence',
            permission: 'scheduled.view',
            load: fn (array $ids, User $user) => ScheduledOccurrence::query()->visibleTo($user)->whereKey($ids)->with(['item.account', 'transaction'])->get(),
            say: $say,
            isFor: fn (ScheduledOccurrence $occurrence, string $on, string $today, User $user): bool => $occurrence->due_on === $on && $isFor($occurrence, $today) && self::mayAnswer($occurrence, $user),
            module: 'scheduled',
            alsoNeeds: ['scheduled.update', 'transactions.create'],
            push: $push,
            reminder: $reminder,
            order: $order,
        );

        return [
            $type(self::SOON, 'scheduled_soon', self::soon(...), fn (ScheduledOccurrence $occurrence, string $today): bool => self::isWaiting($occurrence)
                && $occurrence->transaction_id === null && $occurrence->due_on > $today && $occurrence->item->direction === ScheduledItem::OUTFLOW,
                10, reminder: Reminder::before(self::open(...))),
            $type(self::DUE, 'scheduled_due', self::due(...), fn (ScheduledOccurrence $occurrence, string $today): bool => self::isWaiting($occurrence)
                && $occurrence->due_on <= $today && $occurrence->due_on >= Days::plus($today, -(int) config('notifications.late_days'))
                // What the app records by itself needs nobody, until it could not.
                && ($occurrence->item->posting_mode === ScheduledItem::CONFIRM || $occurrence->problem !== null || $occurrence->needs_person),
                11, reminder: Reminder::after(self::open(...))),
            $type(self::POSTED, 'scheduled_posted', self::posted(...), fn (ScheduledOccurrence $occurrence): bool => $occurrence->status === ScheduledOccurrence::POSTED, 12, push: false),
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function open(string $from, string $to): array
    {
        return ScheduledOccurrence::query()->where('status', ScheduledOccurrence::OPEN)->whereBetween('due_on', [$from, $to])
            ->whereIn('scheduled_item_id', ScheduledItem::query()->where('status', ScheduledItem::ACTIVE)->select('id'))
            ->pluck('due_on', 'id')->all();
    }

    private static function isWaiting(ScheduledOccurrence $occurrence): bool
    {
        return $occurrence->isOpen() && $occurrence->item->status === ScheduledItem::ACTIVE;
    }

    /** As the screen asks: one that waits in an account the member does not see is not theirs to answer. */
    private static function mayAnswer(ScheduledOccurrence $occurrence, User $user): bool
    {
        $gate = Gate::forUser($user);

        return $gate->allows('confirm', $occurrence) && ($occurrence->transaction === null || $gate->allows('view', $occurrence->transaction));
    }

    private static function soon(ScheduledOccurrence $occurrence, string $on, string $day): Said
    {
        return self::said($occurrence, __('scheduled::notifications.is_due', ['name' => Name::in($occurrence->item->title), 'when' => Days::say($on, $day)]),
            __('scheduled::notifications.'.($occurrence->item->posting_mode === ScheduledItem::AUTO ? 'by_itself' : 'asks')));
    }

    private static function due(ScheduledOccurrence $occurrence, string $on, string $day): Said
    {
        $item = $occurrence->item;
        if ($occurrence->isOpen() && $occurrence->problem !== null) {
            return self::said($occurrence, __('scheduled::notifications.not_recorded', ['name' => Name::in($item->title)]), __("scheduled::notifications.problem.{$occurrence->problem}"), Said::ATTENTION);
        }

        return self::said($occurrence, __('scheduled::notifications.is_due', ['name' => Name::in($item->title), 'when' => Days::say($on, $day)]),
            __("scheduled::notifications.tap.{$item->direction}"), pushBody: __("scheduled::notifications.open.{$item->direction}"));
    }

    private static function posted(ScheduledOccurrence $occurrence): Said
    {
        $item = $occurrence->item;

        return self::said($occurrence, __('scheduled::notifications.recorded', ['name' => Name::in($item->title)]),
            __("scheduled::notifications.account.{$item->direction}", ['account' => Name::in($item->account->name)]), $item->direction === ScheduledItem::INFLOW ? Said::POSITIVE : Said::NEUTRAL);
    }

    private static function said(ScheduledOccurrence $occurrence, string $title, string $body, string $tone = Said::NEUTRAL, ?string $pushBody = null): Said
    {
        return new Said($title, $occurrence->item->title, 'calendar-clock', $body, $occurrence->amount, ['kind' => 'scheduled_item', 'id' => $occurrence->scheduled_item_id], $tone, $pushBody);
    }
}
