<?php

namespace App\Modules\Reports\Support;

use App\Modules\Transactions\Models\Transaction;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/** Something the lines of a report can be grouped by. Registered with ReportGroups. */
final readonly class ReportGroup
{
    /**
     * @param  string  $name  a translation key: what one is called, "Project"
     * @param  string  $none  a translation key: the line of what belongs to none, "Without a project"
     * @param  string  $column  with its table, such as `transaction_lines.project_id`
     * @param  Closure(list<string>): array<string, string>|null  $names  the names of those ids, without the ones the acting member may not see: these
     *                                                                    end up in one line, "Others". Null for a group CustomReport adds up itself
     * @param  list<string>  $permissions  all of them
     * @param  string|null  $module  has to be on; null for what is always there
     * @param  (Closure(Builder<Transaction>): mixed)|null  $join  for a column that is not on a transaction or its lines. A line can then be in several groups
     */
    public function __construct(
        public string $key,
        public string $name,
        public string $none,
        public string $column = '',
        public ?Closure $names = null,
        public array $permissions = [],
        public ?string $module = null,
        public ?Closure $join = null,
    ) {}

    public function isOverlapping(): bool
    {
        return $this->join !== null;
    }
}
