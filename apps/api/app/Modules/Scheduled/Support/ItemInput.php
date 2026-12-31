<?php

namespace App\Modules\Scheduled\Support;

use App\Modules\Accounts\Support\EntryAccounts;
use App\Modules\Categories\Models\Category;
use App\Modules\Categories\Support\EntryCategories;
use App\Modules\Contacts\Support\EntryContacts;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Transactions\Models\Transaction;
use Carbon\CarbonImmutable;

/**
 * Puts what a request says into an item, new or not, and holds the rules about how its fields fit together. It holds the
 * account, the category and the contact, so it comes before the turn.
 *
 * @phpstan-type ScheduleData array{frequency: string, interval?: int, starts_on: string, ends_on?: string|null, total_occurrences?: int|null}
 * @phpstan-type ItemData array{kind?: string, title?: string, amount?: Money, account_id?: string, category_id?: string|null, contact_id?: string|null, posting_mode?: string, schedule?: ScheduleData}
 */
final class ItemInput
{
    private const int YEARS_AHEAD = 10;

    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly EntryAccounts $accounts,
        private readonly EntryCategories $categories,
        private readonly EntryContacts $contacts,
        private readonly ExchangeRates $rates,
    ) {}

    /**
     * @param  ItemData  $data  only what changes; a new one needs `kind`, `title`, `amount`, `account_id` and `schedule`
     */
    public function give(ScheduledItem $item, array $data): void
    {
        $kind = $data['kind'] ?? $item->kind;
        $direction = ScheduledItem::KINDS[$kind];
        if ($item->exists && $direction !== $item->direction) {
            throw Refused::field('kind', 'kind_of_other_direction');
        }
        $item->fill(['kind' => $kind, 'direction' => $direction]);
        $item->fill(array_intersect_key($data, array_flip(['title', 'posting_mode'])));
        if ($item->isEstimate() && $item->posting_mode === ScheduledItem::AUTO) {
            throw Refused::field('posting_mode', 'estimate_not_auto');
        }

        $this->account($item, $data['account_id'] ?? $item->account_id, $data['amount'] ?? null);
        if (isset($data['category_id']) && $data['category_id'] !== $item->category_id) {
            $this->categories->one($data['category_id'], $direction === ScheduledItem::INFLOW ? Category::INCOME : Category::EXPENSE);
        }
        if (isset($data['contact_id']) && $data['contact_id'] !== $item->contact_id) {
            $this->contacts->one($data['contact_id']);
        }
        $item->fill(array_intersect_key($data, array_flip(['category_id', 'contact_id'])));
        if (isset($data['schedule'])) {
            $this->schedule($item, $data['schedule']);
        }
    }

    private function account(ScheduledItem $item, string $id, ?Money $amount): void
    {
        $amount ??= $item->amount;
        $currency = $item->currency;
        if ($id !== $item->account_id) {
            $account = $this->accounts->one($id);
            // As for a transaction: a manager would take what somebody else made away from everybody, that member included.
            if ($item->exists && ! $item->isPrivate() && $account->isPrivate() && $item->created_by !== $this->context->userId()) {
                throw ApiException::forbidden('forbidden', __('scheduled::errors.hides_from_others'));
            }
            $item->fill(['account_id' => $account->id, 'visibility' => $account->visibility, 'owner_user_id' => $account->owner_user_id]);
            $currency = $account->currency;
        }
        if ($amount->currency !== $currency) {
            throw Refused::field('amount', 'amount_of_other_currency', ['currency' => $currency]);
        }
        if (! $amount->isPositive() || $amount->amount > Transaction::MAX_AMOUNT) {
            throw Refused::field('amount', 'amount_out_of_range');
        }
        $item->amount = $amount;
    }

    /**
     * @param  ScheduleData  $data
     */
    private function schedule(ScheduledItem $item, array $data): void
    {
        $schedule = Schedule::fromInput($data);
        $goesOn = $item->exists && $schedule->hasRhythmOf($item->schedule());
        $this->ensureFits($schedule, 'schedule.', isNew: ! $goesOn);
        $yesterday = $this->yesterday();
        $item->fill([
            // From the old end on when there is more now. What passed after it was not planned, and is not made up for.
            'generated_until' => $goesOn ? max(min($item->generated_until, $item->schedule()->last() ?? $item->generated_until), $yesterday) : self::dayBefore($schedule->startsOn),
            'frequency' => $schedule->frequency, 'interval' => $schedule->interval, 'starts_on' => $schedule->startsOn,
            'ends_on' => $schedule->endsOn, 'total_occurrences' => $schedule->total,
        ]);
    }

    public function yesterday(): string
    {
        return self::dayBefore($this->rates->today());
    }

    private static function dayBefore(string $day): string
    {
        return CarbonImmutable::parse($day, 'UTC')->subDay()->format('Y-m-d');
    }

    /**
     * @param  string  $prefix  where its fields are in the request
     * @param  bool  $isNew  it begins with this, so not in the past
     */
    public function ensureFits(Schedule $schedule, string $prefix = '', bool $isNew = true): void
    {
        $today = $this->rates->today();
        $problem = match (true) {
            $isNew && $schedule->startsOn < $today => ['starts_on', 'starts_in_the_past'],
            $schedule->startsOn > CarbonImmutable::parse($today, 'UTC')->addYears(self::YEARS_AHEAD)->format('Y-m-d') => ['starts_on', 'starts_too_late'],
            $schedule->endsOn !== null && $schedule->endsOn < $schedule->startsOn => ['ends_on', 'ends_before_it_starts'],
            $schedule->endsTooLate() => ['total_occurrences', 'ends_too_late'],
            default => null,
        };
        if ($problem !== null) {
            throw Refused::field($prefix.$problem[0], $problem[1]);
        }
    }
}
