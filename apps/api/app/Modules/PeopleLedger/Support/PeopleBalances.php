<?php

namespace App\Modules\PeopleLedger\Support;

use App\Modules\Contacts\Models\Contact;
use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Support\BaseTotals;
use App\Modules\Contacts\Support\DueTotals;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Currency\Support\Rate;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Every contact with something open, and what that is. Dues of all kinds, so an invoice counts as a loan does, and both
 * directions beside each other: a client can owe an invoice and have lent money.
 *
 * @phpstan-type Side array<string, mixed>
 */
final class PeopleBalances
{
    public const int DUES_SHOWN = 5;

    /** Where details() leaves what it read. */
    private const string DETAILS = 'people_balance';

    /** What is converted once to know what one minor unit is worth. Large, so that a weak currency keeps its digits. */
    private const int UNIT = 1_000_000_000_000;

    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly ExchangeRates $rates,
        private readonly BaseTotals $base,
        private readonly DueTotals $totals,
    ) {}

    /**
     * The contacts with something open, each with its details when the page is read.
     *
     * @param  bool  $byName  otherwise the one with the most open first
     * @return Builder<Contact>
     */
    public function contacts(bool $byName = false): Builder
    {
        [$factors, $bindings] = $this->factors();
        $open = Due::query()->outstanding()->groupBy('contact_id')->select('contact_id')
            ->selectRaw("round(sum((amount - settled_amount) * {$factors})) as worth", $bindings);
        $contacts = Contact::query()->select(['contacts.*', 'open_dues.worth'])
            ->joinSub($open->toBase(), 'open_dues', fn (JoinClause $join) => $join->on('open_dues.contact_id', '=', 'contacts.id'))
            ->afterQuery($this->details(...));

        return $byName ? $contacts->orderBy('contacts.name_key') : $contacts->orderByDesc('open_dues.worth');
    }

    /** @return array<string, mixed> `DueTotals` in the contract, of what is open */
    public function totals(): array
    {
        return $this->totals->of(Due::query()->outstanding());
    }

    /**
     * @return array{receivable: Side|null, payable: Side|null}
     */
    public static function of(Contact $contact): array
    {
        return $contact->getRelation(self::DETAILS);
    }

    /**
     * What one minor unit of each currency with something open is worth, as SQL. For the order only: every amount that is
     * shown is converted as such.
     *
     * @return array{literal-string, list<string>}
     */
    private function factors(): array
    {
        $currencies = Due::query()->outstanding()->distinct()->orderBy('currency')->pluck('currency')->all();
        $rates = $this->rates->against($this->context->requireWorkspace()->baseCurrency(), array_values($currencies));

        $cases = $bindings = [];
        foreach ($rates as $currency => $rate) {
            if (($factor = self::factor($rate)) !== null) {
                $cases[] = 'when ? then ?::numeric';
                array_push($bindings, $currency, $factor);
            }
        }

        return $cases === [] ? ['0', []] : ['(case currency '.implode(' ', $cases).' else 0 end)', $bindings];
    }

    private static function factor(Rate $rate): ?string
    {
        try {
            return bcdiv((string) $rate->convert(Money::of(self::UNIT, $rate->base))->amount, (string) self::UNIT, 12);
        } catch (ApiException) {
            // Beyond what an amount can be, as for BaseTotals.
            return null;
        }
    }

    /**
     * Two queries for all contacts of a page, and one conversion.
     *
     * @param  Collection<int, Contact>  $contacts
     */
    private function details(Collection $contacts): void
    {
        if ($contacts->isEmpty()) {
            return;
        }
        $of = fn (): Builder => Due::query()->outstanding()->whereIn('contact_id', $contacts->pluck('id')->all());
        $sums = $of()->toBase()->groupBy('contact_id', 'direction', 'currency')->orderBy('currency')
            ->select(['contact_id', 'direction', 'currency'])
            ->selectRaw('sum(amount)::text as amount, sum(settled_amount)::text as settled, count(*) as count, min(due_on) as due_on')
            ->get()->groupBy(fn (object $row): string => "{$row->contact_id}.{$row->direction}");
        $ranked = $of()->select('dues.*')->selectRaw('row_number() over (partition by contact_id, direction order by due_sort, id) as place');
        $dues = Due::query()->whereIn('id', DB::query()->fromSub($ranked->toBase(), 'ranked')->where('place', '<=', self::DUES_SHOWN)->select('id'))
            ->orderBy('due_sort')->orderBy('id')->get()->groupBy(fn (Due $due): string => "{$due->contact_id}.{$due->direction}");

        $remaining = $sums->map(fn (Collection $rows): array => array_values($rows->map(fn (object $row): Money => self::money($row->amount, $row->currency)->minus(self::money($row->settled, $row->currency)))->all()))->all();
        $inBase = $this->base->of($remaining);
        $today = $this->rates->today();

        foreach ($contacts as $contact) {
            $sides = [];
            foreach (Due::DIRECTIONS as $direction) {
                $key = "{$contact->id}.{$direction}";
                $rows = $sums->get($key);
                $sides[$direction] = $rows === null ? null : $this->side($rows, $remaining[$key], $inBase['totals'][$key], $inBase['unconverted_currencies'], $dues->get($key) ?? new Collection, $today);
            }
            $contact->setRelation(self::DETAILS, $sides);
        }
    }

    /**
     * @param  Collection<int, \stdClass>  $rows  one for each currency
     * @param  list<Money>  $remaining  in the same order
     * @param  list<string>  $unconverted
     * @param  Collection<int, Due>  $dues
     * @return Side
     */
    private function side(Collection $rows, array $remaining, Money $inBase, array $unconverted, Collection $dues, string $today): array
    {
        $currencies = array_values($rows->pluck('currency')->all());
        $dueOn = $rows->pluck('due_on')->filter()->min();

        return [
            'remaining_in_base' => $inBase,
            'is_converted' => array_diff($currencies, $unconverted, [$inBase->currency]) !== [],
            'unconverted_currencies' => array_values(array_intersect($currencies, $unconverted)),
            'amounts' => array_values($rows->values()->map(fn (object $row, int $index): array => [
                'amount' => self::money($row->amount, $row->currency),
                'settled' => self::money($row->settled, $row->currency),
                'remaining' => $remaining[$index],
            ])->all()),
            'due_on' => $dueOn,
            'is_overdue' => $dueOn !== null && $dueOn < $today,
            'count' => (int) $rows->sum('count'),
            'dues' => array_values($dues->map(fn (Due $due): array => [
                'id' => $due->id,
                'kind' => $due->kind,
                'title' => $due->title,
                'amount' => $due->amount,
                'settled' => $due->settled,
                'remaining' => $due->remaining(),
                'due_on' => $due->due_on,
                'is_overdue' => $due->isOverdue($today),
            ])->all()),
        ];
    }

    /** More than an integer holds becomes the largest one, as in DueTotals. */
    private static function money(string $sum, string $currency): Money
    {
        return Money::of((int) $sum, $currency);
    }
}
