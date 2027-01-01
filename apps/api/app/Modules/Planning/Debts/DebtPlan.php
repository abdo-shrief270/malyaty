<?php

namespace App\Modules\Planning\Debts;

use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Forecast\Support\Ahead;
use App\Modules\Forecast\Support\Sum;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Carbon\CarbonImmutable;

/** `DebtPlan` in the contract: when the acting member owes nothing any more, and what it costs. */
final class DebtPlan
{
    public const string AVALANCHE = 'avalanche';

    public const string SNOWBALL = 'snowball';

    public const array METHODS = [self::AVALANCHE, self::SNOWBALL];

    public function __construct(private readonly WorkspaceContext $context, private readonly ExchangeRates $rates, private readonly Ahead $ahead, private readonly Debts $debts) {}

    /**
     * @param  int  $extra  minor units of the base currency, each month
     * @return array<string, mixed>
     */
    public function of(string $method, int $extra): array
    {
        [$today, $base] = [$this->rates->today(), $this->context->requireWorkspace()->baseCurrency()];
        [$debts, $withoutRate] = $this->valued($this->debts->seen(), $base);
        usort($debts, fn (Debt $a, Debt $b): int => ($method === self::AVALANCHE ? $b->savesWithEach() <=> $a->savesWithEach() ?: bccomp($b->cost, $a->cost, 6) : 0) ?: $a->left <=> $b->left ?: bccomp($b->cost, $a->cost, 6) ?: $a->record['id'] <=> $b->record['id']);

        $plan = Payoff::of($debts, $today, $extra);
        $money = fn (?int $amount): ?Money => $amount === null ? null : Money::of($amount, $base);
        $months = array_column($plan, 'ends');
        $interest = self::interest($debts, $plan);
        $ofLeast = self::interest($debts, Payoff::of($debts, $today, null));

        return [
            'method' => $method,
            'extra' => $money($extra),
            'starts_on' => self::month($today, 0),
            'ends_on' => $months === [] || in_array(null, $months, true) ? null : self::month($today, max($months)),
            'owed' => $money(Sum::of(...array_map(fn (Debt $debt): int => $debt->left, $debts))),
            'interest' => $money($interest),
            'interest_of_least' => $money($ofLeast),
            'kept' => $money($interest === null || $ofLeast === null ? null : $ofLeast - $interest),
            'first' => $debts === [] ? null : ['record' => $debts[0]->record, 'reason' => $method === self::AVALANCHE && $debts[0]->isCharged() ? 'most_expensive' : 'smallest'],
            'debts' => array_map(fn (Debt $debt, array $of): array => [
                'record' => $debt->record, 'kind' => $debt->kind, 'name' => $debt->name, 'contact_name' => $debt->contactName, 'left' => $money($debt->left), 'rate' => $debt->rate,
                'ends_on' => $of['ends'] === null ? null : self::month($today, $of['ends']), 'problem' => $of['ends'] === null ? self::problem($debt) : null,
            ], $debts, $plan),
            'without_rate' => array_map(fn (Debt $debt): array => ['record' => $debt->record, 'name' => $debt->name, 'left' => Money::of($debt->left, $debt->currency)], $withoutRate),
            'leaves_out' => $this->debts->leavesOut(),
        ];
    }

    private static function problem(Debt $debt): string
    {
        return $debt->card === null && $debt->payments === [] ? 'no_payment' : 'never_ends';
    }

    /**
     * @param  list<Debt>  $debts
     * @param  list<array{ends: int|null, interest: int}>  $plan
     */
    private static function interest(array $debts, array $plan): ?int
    {
        foreach ($plan as $key => $of) {
            // One without a payment has no interest either.
            if ($of['ends'] === null && self::problem($debts[$key]) === 'never_ends') {
                return null;
            }
        }

        return Sum::of(...array_column($plan, 'interest'));
    }

    /**
     * @param  list<Debt>  $debts
     * @return array{list<Debt>, list<Debt>} all in the base currency, and those without a rate as they are
     */
    private function valued(array $debts, string $base): array
    {
        $foreign = array_filter($debts, fn (Debt $debt): bool => $debt->currency !== $base);
        if ($foreign === []) {
            return [$debts, []];
        }
        $amounts = [];
        foreach ($foreign as $key => $debt) {
            foreach ($debt->amounts() as $name => $amount) {
                $amounts["{$key}:{$name}"] = Money::of($amount, $debt->currency);
            }
        }
        [$worth] = $this->ahead->worth($amounts);
        $valued = $withoutRate = [];
        foreach ($debts as $key => $debt) {
            if (! isset($foreign[$key])) {
                $valued[] = $debt;

                continue;
            }
            $in = [];
            foreach (array_keys($debt->amounts()) as $name) {
                $in[$name] = $worth["{$key}:{$name}"] ?? null;
            }
            // All of it, or some amount was more than a number holds.
            if (in_array(null, $in, true)) {
                $withoutRate[] = $debt;
            } elseif ($in['left'] > 0) {
                $valued[] = $debt->in($base, $in);
            }
        }

        return [$valued, $withoutRate];
    }

    private static function month(string $today, int $later): string
    {
        return CarbonImmutable::parse($today, 'UTC')->startOfMonth()->addMonths($later)->format('Y-m');
    }
}
