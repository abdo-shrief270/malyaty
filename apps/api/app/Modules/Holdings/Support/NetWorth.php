<?php

namespace App\Modules\Holdings\Support;

use App\Modules\Contacts\Models\Due;
use App\Modules\CreditCards\Support\Cards;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Currency\Support\Rate;
use App\Modules\Holdings\Models\Holding;
use App\Modules\Kernel\Entitlements\ModuleGate;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Reports\Support\RatesOfDays;
use App\Modules\Reports\Support\Sums;
use Carbon\CarbonImmutable;

/**
 * What the acting member owns less what they owe, on any days: the money in accounts and the holdings, less accounts below zero, payable dues
 * and what other modules register (Liabilities). Each day at its own balances, estimates, prices and rates, and all of them with what the
 * member sees now. That is why nothing of it is stored: a row with everybody's sum would tell one member what another hides, and a row for
 * each would stay when something is hidden, or changed for a day that has passed.
 *
 * Every line is converted and rounded once, and every total is the sum of its lines.
 */
final class NetWorth
{
    /** Dues with a line of their own. */
    public const int DUE_LINES = 20;

    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly ExchangeRates $exchange,
        private readonly RatesOfDays $rates,
        private readonly HoldingWorth $worth,
        private readonly Balances $balances,
        private readonly OwedDues $dues,
        private readonly Liabilities $liabilities,
        private readonly Cards $cards,
        private readonly ModuleGate $modules,
        private readonly Sums $sums,
    ) {}

    /**
     * For today's figures and what has changed in a year. Only today when there was nothing yet.
     *
     * @return list<Position> the earliest first
     */
    public function yearAgoAndToday(): array
    {
        return $this->on([$this->back(12), $this->back(0)], fromTheStart: true);
    }

    /** The same day some months ago, or before another day. */
    private function back(int $months, ?string $from = null): string
    {
        return CarbonImmutable::parse($from ?? $this->exchange->today(), 'UTC')->subMonthsNoOverflow($months)->format('Y-m-d');
    }

    /**
     * Today and the same day of each month before it, as far back as there was anything.
     *
     * @param  string|null  $until  a day that has passed, in the place of today
     * @return list<Position> the earliest first
     */
    public function months(int $months, ?string $until = null): array
    {
        return $this->on(array_map(fn (int $back): string => $this->back($back, $until), range($months, 0)), fromTheStart: true);
    }

    /**
     * Today against the same day a year ago. Null when one of them is not whole, or nothing was there yet.
     *
     * @param  list<Position>  $positions  with both days, as from months(12)
     * @return array{amount: Money, since: string}|null
     */
    public function change(array $positions): ?array
    {
        $today = array_last($positions);
        $yearAgo = $this->back(12);
        $before = array_find($positions, fn (Position $position): bool => $position->day === $yearAgo);

        return $today !== null && $before !== null && $today->isWhole() && $before->isWhole()
            ? ['amount' => $today->net()->minus($before->net()), 'since' => $yearAgo]
            : null;
    }

    /**
     * The currencies without a rate on one of the days.
     *
     * @param  list<Position>  $positions
     * @return list<string>
     */
    public static function missing(array $positions): array
    {
        $missing = array_unique(array_merge(...array_column($positions, 'missing')));
        sort($missing);

        return $missing;
    }

    /**
     * The gold that had no price on one of the days.
     *
     * @param  list<Position>  $positions
     * @return list<array{id: string, name: string}>
     */
    public static function withoutPrice(array $positions): array
    {
        $names = array_replace(...array_column($positions, 'withoutPrice'));

        return array_map(fn (string $id, string $name): array => ['id' => $id, 'name' => $name], array_keys($names), $names);
    }

    /**
     * What is not in it because the member has no right to see any of it.
     *
     * @return list<string>
     */
    public function leavesOut(): array
    {
        $parts = ['accounts', 'dues', ...($this->modules->enabled('scheduled') ? ['scheduled'] : [])];

        return array_values(array_filter($parts, fn (string $part): bool => ! $this->context->can($part.'.view')));
    }

    /**
     * What is in it for the acting member besides the holdings.
     *
     * @return list<string>
     */
    public function parts(): array
    {
        return array_values(array_unique([...array_diff(['accounts', 'dues'], $this->leavesOut()), ...$this->liabilities->parts()]));
    }

    /**
     * The days to pay of the cards with something to pay, by account. Empty when the module for them is off or the member may not see them.
     *
     * @return array<string, string>
     */
    public function cardDays(): array
    {
        $days = [];
        foreach ($this->modules->enabled('credit_cards') && $this->context->can('credit_cards.view') ? $this->cards->visibleTo((string) $this->context->userId()) : [] as $card) {
            if (($toPay = $card->toPay()) !== null) {
                $days[$card->account->id] = $toPay->statement->due_on;
            }
        }

        return $days;
    }

    /**
     * @param  non-empty-list<string>  $days  the earliest first
     * @param  bool  $fromTheStart  without the days before the first account was opened (or, without accounts, before the first holding was added); never without the last day
     * @return list<Position>
     */
    public function on(array $days, bool $fromTheStart = false): array
    {
        $leavesOut = $this->leavesOut();
        $accounts = in_array('accounts', $leavesOut, true) ? [] : $this->balances->on($days);
        $holdings = Holding::query()->visibleTo((string) $this->context->userId())->orderBy('id')->get();
        if ($fromTheStart) {
            $last = (string) array_last($days);
            $start = ($accounts !== [] ? min(array_column($accounts, 'opening_on')) : $holdings->min(fn (Holding $holding): string => $holding->purchased_on ?? $holding->created_at->toDateString())) ?? $last;
            $days = [...array_filter($days, fn (string $day): bool => $day >= $start && $day !== $last), $last];
        }
        $worth = $this->worth->on($holdings, $days);
        $dues = in_array('dues', $leavesOut, true) ? [] : $this->dues->on($days);
        $liabilities = $this->liabilities->on($days);

        $currencies = array_unique([
            ...array_column($accounts, 'currency'), ...$holdings->pluck('currency'), ...array_map(fn (array $owed): string => $owed['due']->currency, $dues),
            ...array_merge(...array_map(fn (Liability $liability): array => array_column($liability->owed, 'currency'), array_merge(...array_values($liabilities)))),
        ]);
        $wanted = [];
        foreach ($currencies as $currency) {
            foreach ($days as $day) {
                $wanted[] = [$currency, $day];
            }
        }
        $rates = $this->rates->in($this->context->requireWorkspace()->baseCurrency(), $wanted);

        $positions = [];
        foreach ($days as $day) {
            $missing = $withoutPrice = [];
            $inBase = function (Money $amount) use ($rates, $day, &$missing): ?Money {
                $base = HoldingWorth::converted($amount, $rates[$amount->currency][$day] ?? null);
                if ($base === null) {
                    $missing[$amount->currency] = true;
                }

                return $base;
            };
            $owned = [...self::money($accounts, $day, $inBase), ...self::things($holdings, $worth, $day, $inBase, $withoutPrice)];
            $owed = [...self::below($accounts, $day, $inBase), ...self::others($liabilities, $day, $inBase), ...self::toPay($dues, $day, $inBase)];
            usort($owned, fn (OwnedLine $a, OwnedLine $b): int => [$b->amount->amount, $a->kind] <=> [$a->amount->amount, $b->kind]);
            usort($owed, fn (OwedLine $a, OwedLine $b): int => [$a->kind === OwedLine::MORE, $b->amount->amount, $a->id] <=> [$b->kind === OwedLine::MORE, $a->amount->amount, $b->id]);
            ksort($missing);
            $positions[] = new Position($day, $owned, $owed, array_keys($missing), $withoutPrice, $this->sums);
        }

        return $positions;
    }

    /**
     * The accounts with money in them, as one line. Those of a currency are added up before they are converted, as in `GET /accounts`.
     *
     * @param  list<object{currency: string, balances: array<string, int>}>  $accounts
     * @param  callable(Money): (Money|null)  $inBase
     * @return list<OwnedLine>
     */
    private static function money(array $accounts, string $day, callable $inBase): array
    {
        $sums = $counts = [];
        foreach ($accounts as $account) {
            $balance = $account->balances[$day];
            if ($balance > 0) {
                $sums[$account->currency] = ($sums[$account->currency] ?? 0) + $balance;
                $counts[$account->currency] = ($counts[$account->currency] ?? 0) + 1;
            }
        }
        $total = null;
        $count = 0;
        foreach ($sums as $currency => $sum) {
            $base = $inBase(Money::of($sum, $currency));
            if ($base !== null) {
                $total = $total?->plus($base) ?? $base;
                $count += $counts[$currency];
            }
        }

        return $total === null ? [] : [new OwnedLine(OwnedLine::ACCOUNTS, $count, $total)];
    }

    /**
     * @param  iterable<Holding>  $holdings
     * @param  array<string, array<string, Worth>>  $worth
     * @param  callable(Money): (Money|null)  $inBase
     * @param  array<string, string>  $withoutPrice
     * @return list<OwnedLine> one for each type
     */
    private static function things(iterable $holdings, array $worth, string $day, callable $inBase, array &$withoutPrice): array
    {
        $lines = [];
        foreach ($holdings as $holding) {
            $is = $worth[$holding->id][$day] ?? null;
            if ($is === null) {
                continue;
            }
            if ($is->amount === null) {
                $withoutPrice[$holding->id] = $holding->name;

                continue;
            }
            $base = $inBase($is->amount);
            if ($base !== null) {
                $line = $lines[$holding->type] ?? null;
                $lines[$holding->type] = $line === null ? new OwnedLine($holding->type, 1, $base, $holding) : new OwnedLine($holding->type, $line->count + 1, $line->amount->plus($base));
            }
        }

        return array_values($lines);
    }

    /**
     * @param  list<object{id: string, name: string, type: string, currency: string, balances: array<string, int>}>  $accounts
     * @param  callable(Money): (Money|null)  $inBase
     * @return list<OwedLine>
     */
    private static function below(array $accounts, string $day, callable $inBase): array
    {
        $lines = [];
        foreach ($accounts as $account) {
            $balance = $account->balances[$day];
            $base = $balance < 0 ? $inBase(Money::of(-$balance, $account->currency)) : null;
            if ($base !== null) {
                $lines[] = new OwedLine(OwedLine::ACCOUNT, $base, $account->id, $account->name, accountType: $account->type);
            }
        }

        return $lines;
    }

    /**
     * @param  array<string, list<Liability>>  $liabilities
     * @param  callable(Money): (Money|null)  $inBase
     * @return list<OwedLine>
     */
    private static function others(array $liabilities, string $day, callable $inBase): array
    {
        $lines = [];
        foreach ($liabilities as $module => $all) {
            foreach ($all as $liability) {
                $owed = $liability->owed[$day] ?? null;
                $base = $owed?->isPositive() ? $inBase($owed) : null;
                if ($base !== null) {
                    $lines[] = new OwedLine($module, $base, $liability->id, $liability->name, dueOn: $liability->dueOn, paymentsLeft: $liability->paymentsLeft);
                }
            }
        }

        return $lines;
    }

    /**
     * The largest dues, each as its line, and the others in one.
     *
     * @param  list<array{due: Due, left: array<string, int>}>  $dues
     * @param  callable(Money): (Money|null)  $inBase
     * @return list<OwedLine>
     */
    private static function toPay(array $dues, string $day, callable $inBase): array
    {
        $lines = [];
        foreach ($dues as ['due' => $due, 'left' => $left]) {
            $base = isset($left[$day]) ? $inBase(Money::of($left[$day], $due->currency)) : null;
            if ($base !== null) {
                $lines[] = new OwedLine(OwedLine::DUE, $base, $due->id, $due->title, $due->contact->name, dueOn: $due->due_on);
            }
        }
        usort($lines, fn (OwedLine $a, OwedLine $b): int => [$b->amount->amount, $a->id] <=> [$a->amount->amount, $b->id]);
        $more = array_slice($lines, self::DUE_LINES);
        if ($more === []) {
            return $lines;
        }
        $sum = array_reduce($more, fn (?Money $sum, OwedLine $line): Money => $sum?->plus($line->amount) ?? $line->amount);

        return [...array_slice($lines, 0, self::DUE_LINES), new OwedLine(OwedLine::MORE, $sum, count: count($more))];
    }
}
