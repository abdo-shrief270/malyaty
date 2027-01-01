<?php

namespace App\Modules\Calendar\Support;

use App\Modules\Calendar\Models\CalendarFeed;
use App\Modules\Currency\Support\Currencies;
use App\Modules\Forecast\Contributors\TransactionsContributor;
use App\Modules\Forecast\Support\Ahead;
use App\Modules\Forecast\Support\Movement;
use App\Modules\Kernel\Money\Money;
use Carbon\CarbonImmutable;

/** What is in a feed right now, for the acting member and in the language that is set. */
final class FeedText
{
    public function __construct(private readonly Ahead $ahead, private readonly Recorded $recorded, private readonly Currencies $currencies) {}

    public function of(CalendarFeed $feed): string
    {
        $outlook = $this->ahead->until($this->ahead->dayIn(12));
        $from = CarbonImmutable::parse($outlook->today, 'UTC')->subMonthNoOverflow()->toDateString();
        $recorded = $this->recorded->planned($from, $outlook->today);
        $isDue = $this->recorded->paying($recorded);

        $events = [];
        foreach ($outlook->movements as $movement) {
            // What is left of this month's part of a goal is wanted today, and tomorrow on the next day.
            $on = $movement->group === Movement::GOALS ? substr($movement->plannedOn, 0, 7).'-01' : $movement->plannedOn;
            $part = $movement->group === Movement::DUES ? CalendarFeed::DUES : ($movement->comesIn() ? CalendarFeed::IN : CalendarFeed::OUT);
            // On the day it was planned for, also when that is over: an event that moves every day would come up again each time.
            if ($on >= $from && in_array($part, $feed->include, true)) {
                $events[] = $this->event($feed, self::uid($movement), $on, $movement->title, $movement->amount, $movement->contactName, $movement->comesIn() ? 'to_come' : 'to_pay');
            }
        }
        foreach ($recorded as $transaction) {
            $comesIn = $transaction->direction === 'in';
            $part = isset($isDue[$transaction->id]) ? CalendarFeed::DUES : ($comesIn ? CalendarFeed::IN : CalendarFeed::OUT);
            if (in_array($part, $feed->include, true)) {
                $uid = $transaction->scheduled_occurrence_id === null ? "transaction-{$transaction->id}" : "scheduled_occurrence-{$transaction->scheduled_occurrence_id}";
                $events[] = $this->event($feed, $uid, $transaction->occurred_on, TransactionsContributor::title($transaction), $transaction->signedAmount(), $transaction->contact?->name, $comesIn ? 'received' : 'paid');
            }
        }

        return ICalendar::write($feed->name, app()->getLocale(), $outlook->today, $events);
    }

    /** The same before and after it waits as a transaction or is recorded. */
    private static function uid(Movement $movement): string
    {
        return match (true) {
            $movement->occurrenceId !== null => "scheduled_occurrence-{$movement->occurrenceId}",
            // A goal has a part in each month, and a card a payment, also before its statement is closed.
            in_array($movement->group, [Movement::GOALS, Movement::CARD], true) => implode('-', $movement->record).'-'.substr($movement->plannedOn, 0, 7),
            default => implode('-', $movement->record),
        };
    }

    /**
     * @return array{uid: string, on: string, summary: string, description: string}
     */
    private function event(CalendarFeed $feed, string $uid, string $on, ?string $title, Money $amount, ?string $contact, string $state): array
    {
        $state = (string) __("calendar::feed.{$state}");
        $title ??= $state;

        return [
            'uid' => $uid,
            'on' => $on,
            'summary' => $feed->shows_amounts ? __('calendar::feed.with_amount', ['title' => $title, 'amount' => $this->money($amount)]) : $title,
            'description' => $contact === null || $contact === $title ? $state : "{$state}\n{$contact}",
        ];
    }

    private function money(Money $money): string
    {
        $decimals = $this->currencies->minorUnit($money->currency);
        $digits = str_pad((string) abs($money->amount), $decimals + 1, '0', STR_PAD_LEFT);
        $whole = (string) preg_replace('/\B(?=(\d{3})+$)/', ',', $decimals === 0 ? $digits : substr($digits, 0, -$decimals));
        $rest = $decimals === 0 ? '' : substr($digits, -$decimals);

        return (string) __('calendar::feed.amount', ['number' => $whole.(trim($rest, '0') === '' ? '' : ".{$rest}"), 'currency' => $money->currency]);
    }
}
