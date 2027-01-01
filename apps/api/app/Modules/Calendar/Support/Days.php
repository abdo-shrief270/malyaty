<?php

namespace App\Modules\Calendar\Support;

use App\Modules\Forecast\Contributors\TransactionsContributor;
use App\Modules\Forecast\Http\Resources\MovementResource;
use App\Modules\Forecast\Support\Ahead;
use App\Modules\Forecast\Support\Movement;
use App\Modules\Forecast\Support\Sum;
use App\Modules\Transactions\Models\Transaction;

/** What happens and happened between two days, for the acting member: the answer of GET /calendar. */
final class Days
{
    /** What is named of each day. The others are only counted. */
    public const int MOST = 5;

    public function __construct(private readonly Ahead $ahead, private readonly Recorded $recorded) {}

    /**
     * @return array<string, mixed>
     */
    public function between(string $from, string $to): array
    {
        $outlook = $this->ahead->until($to);
        $coming = $sums = [];
        foreach ($outlook->movements as $movement) {
            $on = $movement->on($outlook->today);
            if ($on < $from) {
                continue;
            }
            $coming[$on][] = $movement;
            if ($movement->counts) {
                $sums[$movement->comesIn()][] = abs((int) $movement->worth);
            }
        }
        [$recorded, $counts] = $this->recorded->byDay($from, $to, $outlook->accountIds, self::MOST);
        $items = $this->recorded->items(array_merge(...array_values($recorded)));

        $days = array_unique([...array_keys($coming), ...array_keys($counts)]);
        sort($days);

        return [
            'from' => $from,
            'to' => $to,
            'today' => $outlook->today,
            'still_in' => $outlook->money(Sum::of(...$sums[true] ?? [])),
            'still_out' => $outlook->money(Sum::of(...$sums[false] ?? [])),
            'days' => array_map(function (string $on) use ($coming, $recorded, $counts, $items, $outlook): array {
                $movements = $coming[$on] ?? [];
                usort($movements, fn (Movement $a, Movement $b) => abs((int) $b->worth) <=> abs((int) $a->worth));
                $entries = array_slice([
                    ...array_map(fn (Movement $movement) => [...MovementResource::of($movement, $outlook), 'is_done' => false], $movements),
                    ...array_map(fn (Transaction $transaction) => self::done($transaction, $items[$transaction->id] ?? null), $recorded[$on] ?? []),
                ], 0, self::MOST);

                return ['on' => $on, 'entries' => $entries, 'more' => count($movements) + ($counts[$on] ?? 0) - count($entries)];
            }, $days),
            'missing_currencies' => $outlook->missingCurrencies,
        ];
    }

    /**
     * A recorded transaction in the shape of what is to come.
     *
     * @return array<string, mixed>
     */
    private static function done(Transaction $transaction, ?string $itemId): array
    {
        return [
            'on' => $transaction->occurred_on,
            'planned_on' => $transaction->occurred_on,
            'direction' => $transaction->direction,
            'amount' => $transaction->amount,
            'worth' => null,
            'group' => null,
            'kind' => $transaction->type,
            'title' => TransactionsContributor::title($transaction),
            'contact' => $transaction->contact?->only(['id', 'name']),
            'account_id' => $transaction->account_id,
            'record' => ['type' => 'transaction', 'id' => $transaction->id],
            'scheduled_item_id' => $itemId,
            'is_estimate' => false,
            'counts' => false,
            'is_done' => true,
        ];
    }
}
