<?php

use App\Modules\Auth\Models\User;
use App\Modules\Budgets\Support\Month;
use App\Modules\Categories\Models\Category;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Models\Transaction;

/**
 * What the contract says of a month, counted again in the slowest and simplest way there is: from what was planned, as the test wrote it
 * down itself, and from each stored line one by one. It uses nothing of the module but the names of months.
 */
final class SlowPlan
{
    /** @var array<string, string> the mode that was chosen, by month */
    public array $modes = [];

    /** @var list<object{category: string, first: string, last: string|null, amounts: array<string, int>, rollover: bool}> */
    public array $limits = [];

    /** @var array<string, array<string, array{int, bool}>> amount and rollover, by month and category */
    public array $envelopes = [];

    /** @var array<string, array<string, int>> by month and group */
    public array $targets = [];

    /** @var array<string, Category> */
    private array $categories = [];

    /** @var list<Transaction> */
    private array $transactions = [];

    public function __construct(private readonly Workspace $workspace, private readonly string $begin) {}

    public function read(): void
    {
        [$this->categories, $this->transactions] = Tenants::within($this->workspace, fn () => [Category::query()->get()->keyBy('id')->all(), Transaction::query()->with('lines')->get()->all()]);
    }

    private static function last(array $byMonth, string $month): mixed
    {
        ksort($byMonth);

        return array_last(array_filter($byMonth, fn (string $key) => $key <= $month, ARRAY_FILTER_USE_KEY));
    }

    public function mode(string $month): string
    {
        return self::last($this->modes, $month) ?? 'none';
    }

    /** @return list<string> the months of the same mode without a break up to this one, the first one first */
    public function run(string $month): array
    {
        $run = [$month];
        while ($run[0] > $this->begin && $this->mode(Month::plus($run[0], -1)) === $this->mode($month)) {
            array_unshift($run, Month::plus($run[0], -1));
        }

        return $run;
    }

    /** What one line after the other comes to, for those the question is about. */
    private function sum(User $user, string $month, string $type, ?Closure $isMeant = null): int
    {
        $sum = 0;
        foreach ($this->transactions as $row) {
            if ($row->status === 'posted' && $row->type === $type && substr($row->occurred_on, 0, 7) === $month && ($row->visibility === 'workspace' || $row->owner_user_id === $user->id)) {
                foreach ($row->lines as $line) {
                    $sum += $isMeant === null || $isMeant($line->category_id) ? $line->base_amount : 0;
                }
            }
        }

        return $sum;
    }

    public function income(User $user, string $month): int
    {
        return $this->sum($user, $month, 'income');
    }

    /** @param  (Closure(string|null): bool)|null  $isMeant */
    public function expense(User $user, string $month, ?Closure $isMeant = null): int
    {
        return $this->sum($user, $month, 'expense', $isMeant);
    }

    private function parent(?string $id): ?string
    {
        return $id === null ? null : $this->categories[$id]->parent_id;
    }

    /** @return array<string, array{int, int, int, int}> amount, carried over, spent and left, by category */
    public function limitsIn(User $user, string $month): array
    {
        $usages = [];
        foreach ($this->mode($month) === 'category_limit' ? $this->limits : [] as $limit) {
            if ($limit->first > $month || ($limit->last !== null && $limit->last < $month)) {
                continue;
            }
            $left = 0;
            foreach ($this->run($month) as $each) {
                if ($each < $limit->first) {
                    continue;
                }
                $carried = $limit->rollover ? $left : 0;
                $spent = $this->expense($user, $each, fn (?string $id) => $id === $limit->category || $this->parent($id) === $limit->category);
                $left = self::last($limit->amounts, $each) + $carried - $spent;
            }
            $usages[$limit->category] = [self::last($limit->amounts, $month), $carried, $spent, $left];
        }

        return $usages;
    }

    /** @return array{amount: int, spent: int} of all limits, without those inside another */
    public function limitTotal(User $user, string $month): array
    {
        $usages = $this->limitsIn($user, $month);
        $outer = array_filter($usages, fn (string $id) => ! isset($usages[(string) $this->parent($id)]), ARRAY_FILTER_USE_KEY);

        return ['amount' => array_sum(array_column($outer, 0)), 'spent' => array_sum(array_column($outer, 2))];
    }

    /** @return array{usages: array<string, array{int, int, int, int}>, without: int, to_allot: int, from_before: int} */
    public function envelopesIn(User $user, string $month): array
    {
        $left = $stays = [];
        $toAllot = 0;
        foreach ($this->run($month) as $each) {
            $before = $toAllot;
            $carried = [];
            foreach ($left as $id => $amount) {
                $stays[$id] ? $carried[$id] = $amount : $before += $amount;
            }
            $usages = [];
            foreach ($this->envelopes[$each] ?? [] as $id => [, $rollover]) {
                $stays[$id] = $rollover;
            }
            $toAllot = $before + $this->income($user, $each);
            foreach (array_keys($stays) as $id) {
                $amount = $this->envelopes[$each][$id][0] ?? 0;
                // Its own spending, and that of the sub-categories that have no envelope.
                $spent = $this->expense($user, $each, fn (?string $line) => $line === $id || ($this->parent($line) === $id && ! isset($stays[$line])));
                $left[$id] = $amount + ($carried[$id] ?? 0) - $spent;
                $usages[$id] = [$amount, $carried[$id] ?? 0, $spent, $left[$id]];
                $toAllot -= $amount;
            }
            $without = $this->expense($user, $each, fn (?string $line) => ! isset($stays[(string) $line]) && ! isset($stays[(string) $this->parent($line)]));
            $now = $toAllot;
            // It is taken from what there is next month.
            $toAllot -= $without;
        }

        return ['usages' => $usages, 'without' => $without, 'to_allot' => $now, 'from_before' => $before];
    }

    /** @return array<string, array{int, int}> percent and spending, by group, '' for none */
    public function groupsIn(User $user, string $month): array
    {
        $groups = [];
        foreach (['needs', 'wants', 'savings', ''] as $group) {
            $groups[$group] = [self::last($this->targets, $month)[$group] ?? 0, $this->expense($user, $month, fn (?string $id) => (string) ($id === null ? null : $this->categories[$id]->budget_group ?? $this->categories[(string) $this->parent($id)]->budget_group ?? null) === $group)];
        }

        return $groups;
    }
}
