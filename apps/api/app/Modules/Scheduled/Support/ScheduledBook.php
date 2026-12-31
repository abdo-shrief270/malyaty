<?php

namespace App\Modules\Scheduled\Support;

use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Scheduled\Events\ScheduledPosted;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Scheduled\Models\ScheduledOccurrence;
use App\Modules\Transactions\Models\Transaction;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What everything that writes items and occurrences has in common: the turn, the days that are written ahead, and the one way
 * in which an occurrence and its transaction are tied and follow each other.
 *
 * Lock order (README.md): accounts, transactions and what they name first, then the turn, then our own rows, which need no lock
 * of their own because everybody takes the turn.
 */
final class ScheduledBook
{
    /** How far ahead days are written (docs/01-architecture.md §7). */
    private const int MONTHS_AHEAD = 18;

    /** What of an item decides what is recorded for it. */
    private const array RECORDED = ['status', 'posting_mode', 'kind', 'title', 'account_id', 'category_id', 'contact_id'];

    public function __construct(private readonly WorkspaceContext $context, private readonly ExchangeRates $rates) {}

    /** One at a time in a workspace, until the transaction ends. After it lock no account and no transaction. */
    public function takeTurn(): void
    {
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['scheduled:'.$this->context->requireId('Changing scheduled items')]);
    }

    /** Takes the turn and reads an item that the acting member sees. */
    public function item(string $id): ScheduledItem
    {
        $this->takeTurn();

        return ScheduledItem::query()->visibleTo((string) $this->context->userId())->findOrFail($id);
    }

    /** The day up to which days are written now. */
    public function horizon(int $months = self::MONTHS_AHEAD): string
    {
        return CarbonImmutable::parse($this->rates->today(), 'UTC')->addMonthsNoOverflow($months)->format('Y-m-d');
    }

    /**
     * Writes the days that are missing, and brings `next_on` and the status in line with the occurrences. Whoever changed either
     * calls it at the end, with the turn. It saves the item.
     */
    public function bringUpToDate(ScheduledItem $item): void
    {
        $schedule = $item->schedule();
        $horizon = $this->horizon();
        $days = $schedule->between($item->generated_until, $horizon);
        $until = max($horizon, $item->generated_until);
        if ($days === [] && ! $item->occurrences()->where('status', ScheduledOccurrence::OPEN)->where('due_on', '>=', $this->rates->today())->exists()) {
            // Every three years, or beginning in two: the next one is always there.
            $next = $schedule->next($item->generated_until);
            [$days, $until] = $next === null ? [[], $until] : [[$next], $next];
        }
        $this->write($item, $days);

        $item->generated_until = $until;
        $item->next_on = $item->occurrences()->where('status', ScheduledOccurrence::OPEN)->min('due_on');
        $isOver = $item->next_on === null && $schedule->next($until) === null;
        if ($isOver) {
            $item->fill(['status' => ScheduledItem::COMPLETED, 'paused_on' => null]);
        } elseif ($item->status === ScheduledItem::COMPLETED) {
            $item->status = ScheduledItem::ACTIVE;
        }
        $item->save();
    }

    /**
     * Ties a transaction that was recorded just now to its occurrence. The occurrence was read without the turn, because
     * accounts and transactions come first, so this looks again.
     *
     * @param  ScheduledOccurrence  $asRead  with its `item`
     */
    public function tie(ScheduledOccurrence $asRead, Transaction $transaction): void
    {
        $this->takeTurn();
        $userId = $this->context->userId();
        // Null for the daily job on a shared account whose item is of somebody who left.
        $occurrence = ScheduledOccurrence::query()->unrecorded()->when($userId, fn (Builder $query, string $id) => $query->visibleTo($id))->with('item')->find($asRead->id);
        // `item` is missing when it was deleted. It waits for a person when one took it back meanwhile.
        if ($occurrence?->getRelation('item') === null || $occurrence->needs_person !== $asRead->needs_person || ! $occurrence->amount->equals($asRead->amount)
            || $occurrence->item->only(self::RECORDED) !== $asRead->item->only(self::RECORDED)) {
            throw Refused::changed();
        }
        $occurrence->transaction_id = $transaction->id;
        $this->settle($occurrence, $transaction->status);
    }

    /**
     * A transaction got another status, wherever that was done: posted, the occurrence is done; void, it lets go of it. One that
     * was still waiting is skipped by that, and one that had counted is open again.
     */
    public function follow(Transaction $transaction, string $statusBefore): void
    {
        $this->takeTurn();
        $occurrence = ScheduledOccurrence::query()->where('transaction_id', $transaction->id)->first();
        if ($occurrence === null) {
            return;
        }
        if ($transaction->status === Transaction::VOID) {
            $occurrence->transaction_id = null;
            $occurrence->status = $statusBefore === Transaction::POSTED ? ScheduledOccurrence::OPEN : ScheduledOccurrence::SKIPPED;
            $this->release($occurrence);

            return;
        }
        $this->settle($occurrence, $transaction->status);
    }

    /** Stores an occurrence without a transaction that was opened again or skipped. What is due by now waits for a person from here on. */
    public function release(ScheduledOccurrence $occurrence): void
    {
        $item = ScheduledItem::query()->find($occurrence->scheduled_item_id);
        if ($occurrence->isOpen() && $item !== null) {
            // The price or the account can be another one since.
            $occurrence->amount = $item->amount;
        }
        $occurrence->fill(['problem' => null, 'needs_person' => $occurrence->isOpen() && $occurrence->due_on <= $this->rates->today()])->save();
        $this->itemOf($occurrence);
    }

    private function settle(ScheduledOccurrence $occurrence, string $status): void
    {
        $isPosted = $status === Transaction::POSTED;
        $occurrence->fill(['status' => $isPosted ? ScheduledOccurrence::POSTED : ScheduledOccurrence::OPEN, 'problem' => null])->save();
        $this->itemOf($occurrence);
        if ($isPosted) {
            event(new ScheduledPosted($occurrence->workspace_id, $occurrence->id));
        }
    }

    private function itemOf(ScheduledOccurrence $occurrence): void
    {
        // Null when the item was deleted. The transactions stay, and can still be voided.
        $item = ScheduledItem::query()->find($occurrence->scheduled_item_id);
        if ($item !== null) {
            $this->bringUpToDate($item);
        }
    }

    /**
     * @param  list<string>  $days
     */
    private function write(ScheduledItem $item, array $days): void
    {
        $now = now();
        ScheduledOccurrence::query()->insert(array_map(fn (string $day): array => [
            'id' => Str::lower((string) Str::ulid()), 'workspace_id' => $item->workspace_id, 'scheduled_item_id' => $item->id,
            'due_on' => $day, 'amount' => $item->amount->amount, 'currency' => $item->currency, 'created_at' => $now, 'updated_at' => $now,
        ], $days));
    }
}
