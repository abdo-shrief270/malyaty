<?php

namespace App\Modules\Scheduled\Actions;

use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Entitlements\ModuleGate;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Scheduled\Events\ScheduledDue;
use App\Modules\Scheduled\Events\ScheduledTried;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Scheduled\Models\ScheduledOccurrence;
use App\Modules\Scheduled\Support\EntryLines;
use App\Modules\Scheduled\Support\ScheduledBook;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\NotAMember;
use App\Modules\Transactions\Support\OnBehalfOf;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The daily work for the bound workspace, from a job where nobody acts: writes the days ahead, announces what is due, and
 * records it, as posted (`auto`) or as pending (`confirm`). Running it twice, or twice at once, records nothing twice.
 *
 * What cannot be recorded says why in `problem`, is tried again the next day and stops nothing else.
 */
final class ProcessDueOccurrences
{
    /** A day the job missed is caught up. What is older waits for a person: nobody expects a year of entries by themselves. */
    private const int DAYS_TO_CATCH_UP = 7;

    /** One month less than is written, so an item comes up about once a month. */
    private const int MONTHS_AHEAD = 17;

    public function __construct(
        private readonly ModuleGate $modules,
        private readonly ExchangeRates $rates,
        private readonly ScheduledBook $book,
        private readonly RecordOccurrence $record,
        private readonly OnBehalfOf $onBehalfOf,
        private readonly WorkspaceContext $context,
        private readonly EntryLines $lines,
    ) {}

    /**
     * @param  string|null  $itemId  only this one, which was made or changed just now
     */
    public function handle(?string $itemId = null): void
    {
        if (! $this->modules->enabled('scheduled')) {
            return;
        }
        if ($itemId === null) {
            // For a workspace that had the module before they were made with it.
            $this->lines->makeCategories();
        }
        $items = fn (string ...$statuses): Builder => ScheduledItem::query()->whereIn('status', $statuses)->when($itemId, fn (Builder $query) => $query->whereKey($itemId));
        $today = $this->rates->today();

        foreach ($items(ScheduledItem::ACTIVE, ScheduledItem::PAUSED)->where('generated_until', '<', $this->book->horizon(self::MONTHS_AHEAD))->orderBy('id')->pluck('id') as $id) {
            $this->writeAhead($id);
        }

        /** @return Builder<ScheduledOccurrence> */
        $due = fn (): Builder => ScheduledOccurrence::query()->where('scheduled_occurrences.status', ScheduledOccurrence::OPEN)->where('due_on', '<=', $today)
            ->whereIn('scheduled_item_id', $items(ScheduledItem::ACTIVE)->select('id'));
        $this->announce($due());

        $mine = fn (): Builder => $due()->whereNull('transaction_id')->where('needs_person', false);
        DB::transaction(function () use ($mine, $today): void {
            $this->book->takeTurn();
            $mine()->where('due_on', '<', CarbonImmutable::parse($today, 'UTC')->subDays(self::DAYS_TO_CATCH_UP)->format('Y-m-d'))->update(['needs_person' => true]);
        });
        $waiting = $mine()->where(fn (Builder $query) => $query->whereNull('tried_on')->orWhere('tried_on', '<', $today));
        foreach ($waiting->orderBy('due_on')->orderBy('id')->pluck('id') as $id) {
            $this->recordOne($id, $today);
        }
    }

    private function writeAhead(string $itemId): void
    {
        DB::transaction(function () use ($itemId): void {
            $this->book->takeTurn();
            $item = ScheduledItem::query()->find($itemId);
            if ($item !== null) {
                $this->book->bringUpToDate($item);
            }
        });
    }

    /**
     * @param  Builder<ScheduledOccurrence>  $due
     */
    private function announce(Builder $due): void
    {
        DB::transaction(function () use ($due): void {
            $this->book->takeTurn();
            $occurrences = $due->whereNull('announced_at')->get();
            ScheduledOccurrence::query()->whereKey($occurrences->modelKeys())->update(['announced_at' => now()]);
            foreach ($occurrences as $occurrence) {
                event(new ScheduledDue($occurrence->workspace_id, $occurrence->id));
            }
        });
    }

    private function recordOne(string $id, string $today): void
    {
        $occurrence = ScheduledOccurrence::query()->unrecorded()->where('needs_person', false)->with('item')->find($id);
        $item = $occurrence?->getRelation('item');
        if ($occurrence === null || $item === null || $item->status !== ScheduledItem::ACTIVE) {
            return;
        }
        $record = fn () => $this->record->handle($occurrence, $item->posting_mode === ScheduledItem::AUTO ? Transaction::POSTED : Transaction::PENDING);
        try {
            try {
                $this->onBehalfOf->run($item->isPrivate() ? $item->owner_user_id : $item->created_by, $record);
            } catch (NotAMember $e) {
                // On a shared account it goes on for the workspace. A private one is nobody else's to touch.
                $item->isPrivate() ? throw $e : $record();
            }
            event(new ScheduledTried($occurrence->workspace_id, $id));
        } catch (ApiException $e) {
            if ($e->errorCode !== 'occurrence_changed') {
                $this->note($id, self::problem($e), $today);
            }
        } catch (NotAMember) {
            $this->note($id, 'member_left', $today);
        } catch (Throwable $e) {
            report($e);
            $this->note($id, 'other', $today);
        }
    }

    private function note(string $id, string $problem, string $today): void
    {
        DB::transaction(function () use ($id, $problem, $today): void {
            $this->book->takeTurn();
            // None when somebody recorded, skipped or deleted it meanwhile: then there is nothing to tell.
            if (ScheduledOccurrence::query()->unrecorded()->whereKey($id)->update(['problem' => $problem, 'tried_on' => $today]) === 1) {
                event(new ScheduledTried($this->context->requireId(), $id));
            }
        });
    }

    private static function problem(ApiException $e): string
    {
        $fields = array_keys($e->details['fields'] ?? []);

        return match (true) {
            $e->errorCode === 'exchange_rate_missing' => 'rate_missing',
            in_array('account_id', $fields, true) => 'account_archived',
            in_array('contact_id', $fields, true) => 'contact_archived',
            preg_grep('/^lines\.\d+\.category_id$/', $fields) !== [] => 'category_archived',
            default => 'other',
        };
    }
}
