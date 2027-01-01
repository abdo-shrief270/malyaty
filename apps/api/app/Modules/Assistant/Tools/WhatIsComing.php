<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;
use App\Modules\Currency\Support\ExchangeRates;
use Carbon\CarbonImmutable;

final class WhatIsComing extends ReadTool
{
    /** With the first one. As many as the API takes at once. */
    private const int MOST_DAYS = 62;

    private const int DAYS = 7;

    public function name(): string
    {
        return 'what_is_coming';
    }

    public function description(): string
    {
        return 'What has to be paid and what comes in, day by day and all in one: what repeats, what is owed, cards to pay and what waits to be confirmed, with the totals `still_out` and `still_in`. For "what do I have to pay next week" take this. What is late stands under today. To record or settle one of them, find it with `list_scheduled` or `list_dues`.';
    }

    protected function module(): string
    {
        return 'calendar';
    }

    protected function permissions(): array
    {
        return ['calendar.view'];
    }

    protected function fields(): array
    {
        return [
            'from' => self::day('Today when left out, and never before.'),
            'to' => self::day('The last day, at most two months after the first. A week when left out.'),
        ];
    }

    public function read(ToolInput $input, InnerApi $api): array
    {
        $today = app(ExchangeRates::class)->today();
        $from = max($input->text('from') ?? $today, $today);
        $to = self::later($input->text('to') ?? $from, $input->has('to') ? 0 : self::DAYS - 1);
        if ($to < $today) {
            throw Refusal::input('These days are over. What was recorded on them is in `find_transactions`.');
        }
        $calendar = $api->get('calendar', ['from' => $from, 'to' => min($to, self::later($from, self::MOST_DAYS - 1))])['data'];

        $days = [];
        foreach ($calendar['days'] as $day) {
            $coming = array_filter($day['entries'], fn (array $one): bool => ! $one['is_done']);
            if ($coming !== []) {
                // The API names the first five, those that are recorded last.
                $isAll = count($coming) < count($day['entries']) || $day['more'] === 0;
                $days[] = ['on' => $day['on'], 'coming' => array_map(AheadView::movement(...), array_values($coming)),
                    ...($isAll ? [] : [$day['on'] === $today ? 'more_with_what_is_recorded_today' : 'more' => $day['more']])];
            }
        }

        return ['from' => $calendar['from'], 'to' => $calendar['to'], 'still_out' => $calendar['still_out'], 'still_in' => $calendar['still_in'], 'days' => $days,
            'currencies_left_out' => $calendar['missing_currencies']];
    }

    private static function later(string $day, int $days): string
    {
        return CarbonImmutable::hasFormat($day, 'Y-m-d') ? CarbonImmutable::parse($day, 'UTC')->addDays($days)->toDateString() : throw Refusal::input('`from` and `to` must be as YYYY-MM-DD.');
    }
}
