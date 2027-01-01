<?php

namespace App\Modules\Scheduled\Support;

use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Support\EntryAccounts;
use App\Modules\Categories\Models\Category;
use App\Modules\Categories\Support\EntryCategories;
use App\Modules\Contacts\Support\EntryContacts;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Scheduled\Models\ScheduledItem;
use Carbon\CarbonImmutable;

/**
 * Puts what a request says into an item, new or not, and holds the rules about how its fields fit together. It holds the
 * account, the category and the contact, so it comes before the turn.
 *
 * @phpstan-type ScheduleData array{frequency: string, interval?: int, starts_on: string, ends_on?: string|null, total_occurrences?: int|null}
 * @phpstan-type LoanData array{principal: Money, annual_rate: numeric-string, method: string}
 * @phpstan-type ItemData array{kind?: string, direction?: string, title?: string, amount?: Money, account_id?: string, category_id?: string|null, contact_id?: string|null, posting_mode?: string, schedule?: ScheduleData, loan?: LoanData, paid_before?: int, turn?: int, fee?: Money|null, total?: Money}
 */
final class ItemInput
{
    private const int YEARS_AHEAD = 10;

    /** What makes a plan. A change of one makes all of its days anew. */
    public const array TERMS = ['amount', 'direction', 'schedule', 'loan', 'paid_before', 'turn', 'fee', 'total'];

    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly EntryAccounts $accounts,
        private readonly EntryCategories $categories,
        private readonly EntryContacts $contacts,
        private readonly ExchangeRates $rates,
    ) {}

    /**
     * @param  ItemData  $data  only what changes; a new one needs `kind`, `title`, `account_id`, `schedule` and an `amount` or a `loan`.
     *                          `total` is for instalments, in place of `amount`: what all payments are together
     */
    public function give(ScheduledItem $item, array $data): void
    {
        $this->kind($item, $data);
        $item->fill(array_intersect_key($data, array_flip(['title', 'posting_mode'])));
        if ($item->isEstimate() && $item->posting_mode === ScheduledItem::AUTO) {
            throw Refused::field('posting_mode', 'estimate_not_auto');
        }

        $currency = $this->account($item, $data['account_id'] ?? $item->account_id);
        if (isset($data['category_id']) && $item->hasOwnCategories()) {
            throw Refused::field('category_id', 'has_own_categories');
        }
        if (isset($data['category_id']) && $data['category_id'] !== $item->category_id) {
            $this->categories->one($data['category_id'], $item->direction === ScheduledItem::INFLOW ? Category::INCOME : Category::EXPENSE);
        }
        if (isset($data['contact_id']) && $data['contact_id'] !== $item->contact_id) {
            $this->contacts->one($data['contact_id']);
        }
        $item->fill(array_intersect_key($data, array_flip(['category_id', 'contact_id'])));
        if (isset($data['schedule'])) {
            $this->schedule($item, $data['schedule']);
        }
        $this->terms($item, $data, $currency);
    }

    /**
     * Something that is only looked at: its terms, without an account.
     *
     * @param  ItemData  $data  `total` is for instalments and a purchase, in place of `amount`
     * @param  ScheduleData  $schedule
     */
    public function preview(array $data, array $schedule): ScheduledItem
    {
        $item = new ScheduledItem;
        $this->kind($item, $data);
        $this->fillSchedule($item, Schedule::fromInput($schedule));
        $this->terms($item, $data, ($data['loan']['principal'] ?? $data['total'] ?? $data['amount'] ?? throw Refused::field('amount', 'needed_for_kind'))->currency, prefix: '');

        return $item;
    }

    /**
     * @param  ItemData  $data
     */
    private function kind(ScheduledItem $item, array $data): void
    {
        $kind = $data['kind'] ?? $item->kind;
        if ($item->exists && $kind !== $item->kind && ($item->isPaidInParts() || in_array($kind, ScheduledItem::PLANS, true))) {
            throw Refused::field('kind', 'kind_is_fixed');
        }
        $direction = ScheduledItem::KINDS[$kind];
        if ($kind === ScheduledItem::LOAN) {
            $direction = $data['direction'] ?? ($item->exists ? $item->direction : $direction);
        } elseif (isset($data['direction']) && $data['direction'] !== $direction) {
            throw Refused::field('direction', 'direction_of_kind');
        }
        if ($item->exists && $kind !== ScheduledItem::LOAN && $direction !== $item->direction) {
            throw Refused::field('kind', 'kind_of_other_direction');
        }
        $item->fill(['kind' => $kind, 'direction' => $direction]);
    }

    /**
     * How much it is each time, and for what is paid in parts everything that Support\Plan needs.
     *
     * @param  ItemData  $data
     * @param  string  $prefix  where the fields of the schedule are in the request
     */
    private function terms(ScheduledItem $item, array $data, string $currency, string $prefix = 'schedule.'): void
    {
        foreach (['loan' => ScheduledItem::LOAN, 'turn' => ScheduledItem::GAMEYA, 'fee' => ScheduledItem::CARD_INSTALLMENT] as $field => $kind) {
            if (isset($data[$field]) && $item->kind !== $kind) {
                throw Refused::field($field, 'not_for_kind');
            }
        }
        if (isset($data['total']) && ! in_array($item->kind, [ScheduledItem::INSTALLMENT, ScheduledItem::CARD_INSTALLMENT], true)) {
            throw Refused::field('total', 'not_for_kind');
        }
        if (! $item->isPaidInParts()) {
            if (($data['paid_before'] ?? 0) > 0) {
                throw Refused::field('paid_before', 'not_for_kind');
            }
            $item->amount = self::checked($data['amount'] ?? $item->getAttribute('amount'), $currency, 'amount');

            return;
        }
        if (array_intersect_key($data, array_flip(self::TERMS)) === []) {
            // Moved to an account in another currency, for which it would need new ones.
            self::checked($item->total, $currency, $item->kind === ScheduledItem::LOAN ? 'loan' : 'amount');

            return;
        }

        // Before the currency of the item can be another one.
        $fee = array_key_exists('fee', $data) ? $data['fee'] : $item->fee;
        $item->paid_before = $data['paid_before'] ?? $item->paid_before;
        if ($item->schedule()->count() === null) {
            throw Refused::field($prefix.'total_occurrences', 'plan_needs_end');
        }
        $count = Plan::count($item);
        if ($count > Plan::MAX_PAYMENTS) {
            throw Refused::field($prefix.'total_occurrences', 'plan_too_long', ['max' => Plan::MAX_PAYMENTS]);
        }
        $item->kind === ScheduledItem::LOAN ? $this->loan($item, $data, $currency, $count) : $this->parts($item, $data, $currency, $count, $prefix);

        if ($item->kind === ScheduledItem::GAMEYA) {
            $item->turn = $data['turn'] ?? $item->turn ?? throw Refused::field('turn', 'needed_for_kind');
            if ($item->turn > $count) {
                throw Refused::field('turn', 'turn_after_the_last', ['count' => $count]);
            }
        }
        $item->fee = $fee === null ? null : self::checked($fee, $currency, 'fee');
        if ($fee !== null && $item->paid_before > 0) {
            throw Refused::field('fee', 'fee_is_paid');
        }
    }

    /**
     * @param  ItemData  $data
     */
    private function loan(ScheduledItem $item, array $data, string $currency, int $count): void
    {
        if (isset($data['amount'])) {
            throw Refused::field('amount', 'not_for_kind');
        }
        if (isset($data['loan'])) {
            $item->fill(['total' => $data['loan']['principal'], 'annual_rate' => $data['loan']['annual_rate'], 'rate_method' => $data['loan']['method']]);
        }
        $total = self::checked($item->total ?? throw Refused::field('loan', 'needed_for_kind'), $currency, 'loan.principal');
        if ($total->amount < $count) {
            throw Refused::field('loan.principal', 'amount_out_of_range');
        }
        $parts = Plan::ofLoan($item) ?? throw Refused::field('loan.annual_rate', 'loan_makes_no_sense');
        $item->amount = Money::of(array_sum($parts[0]), $currency);
    }

    /**
     * Without interest: the payments are all the same, or one amount is divided over them.
     *
     * @param  ItemData  $data
     */
    private function parts(ScheduledItem $item, array $data, string $currency, int $count, string $prefix): void
    {
        $amount = $data['amount'] ?? null;
        if ($item->kind === ScheduledItem::GAMEYA) {
            $amount ??= $item->getAttribute('amount');
        }
        if ($amount !== null) {
            $amount = self::checked($amount, $currency, 'amount');
            // Both far below the size of an integer.
            $item->total = self::checked($amount->times($count), $currency, 'amount');
        } else {
            // The whole stays when only the number of payments is another one.
            $item->total = self::checked($data['total'] ?? $item->total ?? throw Refused::field('amount', 'needed_for_kind'), $currency, isset($data['total']) ? 'total' : 'amount');
            if ($item->total->amount < $count) {
                throw Refused::field($prefix.'total_occurrences', 'plan_too_long', ['max' => $item->total->amount]);
            }
        }
        $item->amount = Money::of(intdiv($item->total->amount, $count), $currency);
    }

    private static function checked(?Money $amount, string $currency, string $field): Money
    {
        return match (true) {
            $amount === null => throw Refused::field($field, 'needed_for_kind'),
            $amount->currency !== $currency => throw Refused::field($field, 'amount_of_other_currency', ['currency' => $currency]),
            ! $amount->isPositive() || $amount->amount > ScheduledItem::MAX_AMOUNT => throw Refused::field($field, 'amount_out_of_range'),
            default => $amount,
        };
    }

    /** @return string the currency of the account */
    private function account(ScheduledItem $item, string $id): string
    {
        $currency = $item->currency;
        if ($id !== $item->account_id) {
            $account = $this->accounts->one($id);
            if ($item->kind === ScheduledItem::CARD_INSTALLMENT && $account->type !== Account::CREDIT_CARD) {
                throw Refused::field('account_id', 'needs_a_card');
            }
            // As for a transaction: a manager would take what somebody else made away from everybody, that member included.
            if ($item->exists && ! $item->isPrivate() && $account->isPrivate() && $item->created_by !== $this->context->userId()) {
                throw ApiException::forbidden('forbidden', __('scheduled::errors.hides_from_others'));
            }
            $item->fill(['account_id' => $account->id, 'visibility' => $account->visibility, 'owner_user_id' => $account->owner_user_id]);
            $currency = $account->currency;
        }

        return $currency;
    }

    /**
     * @param  ScheduleData  $data
     */
    private function schedule(ScheduledItem $item, array $data): void
    {
        $schedule = Schedule::fromInput($data);
        $goesOn = $item->exists && $schedule->hasRhythmOf($item->schedule());
        $this->ensureFits($schedule, 'schedule.', isNew: ! $goesOn);
        // From the old end on when there is more now. What passed after it was not planned, and is not made up for.
        $item->generated_until = $goesOn ? max(min($item->generated_until, $item->schedule()->last() ?? $item->generated_until), $this->yesterday()) : self::dayBefore($schedule->startsOn);
        $this->fillSchedule($item, $schedule);
    }

    private function fillSchedule(ScheduledItem $item, Schedule $schedule): void
    {
        $item->fill([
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
