<?php

namespace App\Modules\CreditCards\Support;

use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/**
 * What moved on a card after a day, by day, with its balance at the same moment. All figures of a card come from here, so that they always
 * add up with each other. Only what is posted counts. Minor units.
 */
final readonly class CardLedger
{
    /** Before every transaction there can be. */
    public const string FROM_THE_BEGINNING = '0001-01-01';

    private const string NO_END = '9999-12-31';

    /**
     * @param  int  $balance  that of the account: what is owed is below zero
     * @param  int  $cameInBefore  up to the first day that is known, which is not among the days
     * @param  array<string, array{int, int}>  $days  what came in and what went out, the first day first
     */
    private function __construct(private int $balance, private int $cameInBefore, private array $days) {}

    /**
     * In one query, so a payment that comes in meanwhile is either in all of it or in nothing.
     *
     * @param  array<string, string>  $since  by account, which went through `visibleTo` or is read for nobody: the days after this one are known
     * @return array<string, self> by account
     */
    public static function read(array $since, WorkspaceContext $context): array
    {
        if ($since === []) {
            return [];
        }
        $wanted = implode(', ', array_fill(0, count($since), '(?, ?::date)'));
        $rows = DB::select(<<<SQL
            select a.id, a.current_balance_amount as balance, before.came_in as came_in_before, t.occurred_on as day, t.came_in, t.went_out
            from (values {$wanted}) as wanted (id, since) join accounts a on a.id = wanted.id and a.workspace_id = ?
            cross join lateral (
                select coalesce(sum(amount), 0)::bigint as came_in from transactions
                where account_id = a.id and status = 'posted' and deleted_at is null and direction = 'in' and occurred_on <= wanted.since
            ) before
            left join lateral (
                select occurred_on, coalesce(sum(amount) filter (where direction = 'in'), 0)::bigint as came_in, coalesce(sum(amount) filter (where direction = 'out'), 0)::bigint as went_out
                from transactions where account_id = a.id and status = 'posted' and deleted_at is null and occurred_on > wanted.since group by occurred_on
            ) t on true order by a.id, t.occurred_on
            SQL, [...array_merge(...array_map(null, array_keys($since), array_values($since))), $context->requireId('Reading cards')]);

        $read = [];
        foreach ($rows as $row) {
            $read[$row->id] ??= [(int) $row->balance, (int) $row->came_in_before, []];
            if ($row->day !== null) {
                $read[$row->id][2][$row->day] = [(int) $row->came_in, (int) $row->went_out];
            }
        }

        return array_map(fn (array $one): self => new self(...$one), $read);
    }

    /** What is owed now. Below zero when more was paid than that. */
    public function owed(): int
    {
        return -$this->balance;
    }

    /** What was owed at the end of a day, not before the first one that is known. */
    public function owedOn(string $day): int
    {
        return $this->owed() + $this->cameIn($day) - $this->wentOut($day);
    }

    /** Payments and refunds after a day, up to and with another. */
    public function cameIn(string $after, string $until = self::NO_END): int
    {
        return $this->sum(0, $after, $until);
    }

    /** Everything that ever came in up to and with a day, not before the first one that is known. */
    public function cameInUpTo(string $day): int
    {
        return $this->cameInBefore + $this->sum(0, self::FROM_THE_BEGINNING, $day);
    }

    /** What was bought after a day, with fees and everything else that goes off the card. */
    public function wentOut(string $after): int
    {
        return $this->sum(1, $after, self::NO_END);
    }

    /** The day on which this much had come in since another day, or null when it has not. */
    public function dayWhenIn(int $amount, string $after): ?string
    {
        foreach ($this->days as $day => [$in]) {
            if ($day > $after && $in > 0 && ($amount -= $in) <= 0) {
                return $day;
            }
        }

        return null;
    }

    private function sum(int $which, string $after, string $until): int
    {
        $sum = 0;
        foreach ($this->days as $day => $amounts) {
            $sum += $day > $after && $day <= $until ? $amounts[$which] : 0;
        }

        return $sum;
    }
}
