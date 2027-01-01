<?php

namespace App\Modules\Reports\Support;

use App\Modules\Kernel\Money\Money;
use App\Modules\Transactions\Models\Transaction;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;

/**
 * The report a member puts together: spending, income or both, by anything in ReportGroups. It adds up nothing in a way of its own:
 * categories are those of ByCategory, months those of Trend, and everything else groups PostedLines.
 *
 * @phpstan-type Sum array{income: numeric-string, expense: numeric-string}
 * @phpstan-type Row array{type: string, id: string|null, name: string, period: array{from: string, to: string}|null, income: numeric-string, expense: numeric-string}
 * @phpstan-type Amounts array{amount: Money, income: Money|null, expense: Money|null}
 * @phpstan-type Entry array{type: string, id: string|null, name: string, period: array{from: string, to: string}|null, amount: Money, income: Money|null, expense: Money|null, share: int|null}
 * @phpstan-type Answer array{period: array{from: string, to: string}, show: string, by: array{key: string, name: string}, is_overlapping: bool, total: Amounts, entries: list<Entry>, not_counted: list<array{name: string, direction: string, amount: Money}>}
 */
final class CustomReport
{
    public const string RECORD = 'record';

    public const string NONE = 'none';

    public const string MONTH = 'month';

    public const string OTHERS = 'others';

    /** How many entries a client gets. */
    public const int ENTRIES = 200;

    private const array NOTHING = ['income' => '0', 'expense' => '0'];

    public function __construct(
        private readonly PostedLines $lines,
        private readonly ByCategory $byCategory,
        private readonly Trend $trend,
        private readonly ReportGroups $groups,
        private readonly ResolveFilters $resolve,
        private readonly HandedOver $handedOver,
        private readonly Sums $sums,
    ) {}

    /**
     * @param  int  $most  what is beyond so many entries is one line
     * @return Answer
     */
    public function of(CustomQuestion $question, int $most = self::ENTRIES): array
    {
        $group = $this->groups->get($question->by);
        $filters = $this->resolve->handle($question->ids, $question->type());
        $rows = match ($group->key) {
            ReportGroups::MONTH => $this->months($question->period, $filters),
            ReportGroups::CATEGORY => $this->named($group, $this->categories($question->period, $filters), $most),
            default => $this->named($group, $this->grouped($group, $question->period, $filters), $most),
        };
        // What is in several groups counts once in the total.
        $total = $group->isOverlapping() ? $this->whole($question->period, $filters) : self::add($rows);
        $all = self::worth($question->show, $total);

        return [
            'period' => $question->period->toArray(),
            'show' => $question->show,
            'by' => ['key' => $group->key, 'name' => (string) __($group->name)],
            'is_overlapping' => $group->isOverlapping(),
            'total' => $this->amounts($question->show, $total),
            'entries' => array_map(fn (array $row): array => [
                'type' => $row['type'], 'id' => $row['id'], 'name' => $row['name'], 'period' => $row['period'],
                ...$this->amounts($question->show, $row),
                'share' => $question->show === CustomQuestion::FLOW ? null : Sums::share(self::worth($question->show, $row), $all),
            ], $rows),
            'not_counted' => $this->handedOver->of($question->period, $filters),
        ];
    }

    /** @return list<Row> in their order, the empty ones too */
    private function months(Period $period, ReportFilters $filters): array
    {
        return array_map(fn (array $bucket): array => [
            'type' => self::MONTH, 'id' => null, 'name' => self::month($bucket['from']), 'period' => ['from' => $bucket['from'], 'to' => $bucket['to']],
            'income' => (string) $bucket['income']->amount, 'expense' => (string) $bucket['expense']->amount,
        ], $this->trend->of($period, Interval::Month, $filters)['buckets']);
    }

    /** "January 2026" */
    public static function month(string $day): string
    {
        return CarbonImmutable::parse($day, 'UTC')->settings(['locale' => app()->getLocale()])->isoFormat('MMMM YYYY');
    }

    /** @return array{array<string, Sum>, array<string, string>} the sums by id, '' for none, and the names */
    private function categories(Period $period, ReportFilters $filters): array
    {
        $sums = $names = [];
        foreach ($filters->type === null ? [Transaction::INCOME, Transaction::EXPENSE] : [$filters->type] as $type) {
            foreach ($this->byCategory->of($period, $filters->ofType($type))['categories'] as $entry) {
                $id = $entry['category']['id'] ?? '';
                $sums[$id] ??= self::NOTHING;
                $sums[$id][$type === Transaction::INCOME ? 'income' : 'expense'] = (string) $entry['amount']->amount;
                $names[$id] = $entry['category']['name'] ?? '';
            }
        }

        return [$sums, $names];
    }

    /** @return array{array<string, Sum>, array<string, string>} */
    private function grouped(ReportGroup $group, Period $period, ReportFilters $filters): array
    {
        $rows = ManyRows::read(function () use ($group, $period, $filters) {
            $lines = $this->lines->in($period, $filters);
            if ($group->join !== null) {
                ($group->join)($lines);
            }

            return self::both($lines->toBase())->groupBy($group->column)->addSelect("{$group->column} as group_id")->get();
        });
        $sums = [];
        foreach ($rows as $row) {
            $sums[(string) $row->group_id] = ['income' => Sums::read($row->income), 'expense' => Sums::read($row->expense)];
        }
        $ids = array_values(array_filter(array_map(strval(...), array_keys($sums)), fn (string $id): bool => $id !== ''));

        return [$sums, $ids === [] || $group->names === null ? [] : ($group->names)($ids)];
    }

    /** @return Sum */
    private function whole(Period $period, ReportFilters $filters): array
    {
        $row = ManyRows::read(fn () => self::both($this->lines->in($period, $filters)->toBase())->first());

        return ['income' => Sums::read($row?->income), 'expense' => Sums::read($row?->expense)];
    }

    private static function both(Builder $lines): Builder
    {
        return $lines
            ->selectRaw('sum(transaction_lines.base_amount) filter (where transactions.type = ?)::text as income', [Transaction::INCOME])
            ->selectRaw('sum(transaction_lines.base_amount) filter (where transactions.type = ?)::text as expense', [Transaction::EXPENSE]);
    }

    /**
     * The biggest first, and last in one line what has no place or no name.
     *
     * @param  array{array<string, Sum>, array<string, string>}  $found
     * @return list<Row>
     */
    private function named(ReportGroup $group, array $found, int $most): array
    {
        [$sums, $names] = $found;
        $size = array_map(fn (array $sum): string => bcadd($sum['income'], $sum['expense'], 0), $sums);
        $ids = array_map(strval(...), array_keys($sums));
        usort($ids, fn (string $one, string $other): int => bccomp($size[$other], $size[$one]) ?: $one <=> $other);

        $rows = $others = [];
        foreach ($ids as $id) {
            if (($id !== '' && ! isset($names[$id])) || count($rows) === $most) {
                $others[] = $sums[$id];

                continue;
            }
            $rows[] = $id === ''
                ? ['type' => self::NONE, 'id' => null, 'name' => (string) __($group->none), 'period' => null, ...$sums[$id]]
                : ['type' => self::RECORD, 'id' => $id, 'name' => $names[$id], 'period' => null, ...$sums[$id]];
        }

        return $others === [] ? $rows : [...$rows, ['type' => self::OTHERS, 'id' => null, 'name' => (string) __('reports::custom.others'), 'period' => null, ...self::add($others)]];
    }

    /**
     * @param  list<Sum>|list<Row>  $sums
     * @return Sum
     */
    private static function add(array $sums): array
    {
        return ['income' => Sums::add(array_column($sums, 'income')), 'expense' => Sums::add(array_column($sums, 'expense'))];
    }

    /**
     * What was asked for.
     *
     * @param  Sum|Row  $sum
     * @return numeric-string
     */
    private static function worth(string $show, array $sum): string
    {
        return match ($show) {
            CustomQuestion::SPENDING => $sum['expense'],
            CustomQuestion::INCOME => $sum['income'],
            default => bcsub($sum['income'], $sum['expense'], 0),
        };
    }

    /**
     * @param  Sum|Row  $sum
     * @return Amounts
     */
    private function amounts(string $show, array $sum): array
    {
        $isFlow = $show === CustomQuestion::FLOW;

        return [
            'amount' => $this->sums->money(self::worth($show, $sum)),
            'income' => $isFlow ? $this->sums->money($sum['income']) : null,
            'expense' => $isFlow ? $this->sums->money($sum['expense']) : null,
        ];
    }
}
