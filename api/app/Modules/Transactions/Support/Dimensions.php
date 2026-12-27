<?php

namespace App\Modules\Transactions\Support;

use Closure;

/**
 * The columns that say what else a line or a transaction belongs to: `project_id`, `department_id`, `cost_center_id` and
 * `branch_id`. Their modules come later. Until one of them registers here, a value for its column is refused:
 *
 *     $this->app->make(Dimensions::class)->register('project_id',
 *         fn (array $ids, array $current) => $this->app->make(EntryProjects::class)->many($ids, $current));
 *
 * The closure is what EntryAccounts and EntryContacts do for theirs: it gets ids by the field they came in (such as
 * `lines.0.project_id`) and the ids the transaction has already, holds the rows until the transaction ends, and throws
 * `422 validation_failed` on the fields that are wrong, also while its module is switched off. A value that stays is not
 * asked about, so a record keeps what it has.
 */
final class Dimensions
{
    /** @var array<string, Closure(array<string, string>, list<string>): mixed> */
    private array $resolvers = [];

    /**
     * @param  Closure(array<string, string>, list<string>): mixed  $hold
     */
    public function register(string $column, Closure $hold): void
    {
        $this->resolvers[$column] = $hold;
    }

    /**
     * @param  string  $column  one of the four
     * @param  array<string, string>  $ids  by field, without the ones that stay
     * @param  list<string>  $current
     */
    public function hold(string $column, array $ids, array $current): void
    {
        if ($ids === []) {
            return;
        }
        $resolver = $this->resolvers[$column] ?? throw Refused::fields(array_map(fn () => 'dimension_unavailable', $ids));
        $resolver($ids, $current);
    }
}
