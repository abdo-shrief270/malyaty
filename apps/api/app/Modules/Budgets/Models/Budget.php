<?php

namespace App\Modules\Budgets\Models;

use App\Modules\Budgets\Support\Month;
use App\Modules\Categories\Models\Category;
use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use App\Modules\Kernel\Money\Money;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The most to spend on a category, a project or a cost center, in each month or in all days between two; or the part of the
 * income that a budget group gets. Shared by the workspace. Written only with the turn of Support\BudgetBook.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $scope_type
 * @property string|null $scope_id
 * @property string|null $scope_key only of a budget group
 * @property string $period
 * @property string|null $currency
 * @property int|null $percent only of a budget group
 * @property bool $rollover
 * @property string $starts_on Y-m-d
 * @property string|null $ends_on Y-m-d
 * @property list<int> $alert_thresholds
 * @property string|null $created_by
 * @property-read Collection<int, BudgetAmount> $amounts
 * @property-read Category|null $category
 */
class Budget extends Model
{
    use BelongsToWorkspace, HasUlid;

    public const string CATEGORY = 'category';

    public const string GROUP = 'budget_group';

    public const string PROJECT = 'project';

    public const string COST_CENTER = 'cost_center';

    /** The column of a transaction line that names the scope, for the scopes that count in every mode. */
    public const array DIMENSIONS = [self::PROJECT => 'project_id', self::COST_CENTER => 'cost_center_id'];

    public const string MONTHLY = 'monthly';

    public const string TOTAL = 'total';

    public const array DEFAULT_THRESHOLDS = [80, 100];

    public const int MAX_AMOUNT = Transaction::MAX_AMOUNT;

    /** Of projects and cost centers. Categories have an end of their own. */
    public const int MAX_RUNNING = 500;

    /** What an answer with a budget needs loaded. */
    public const array SHOWN = ['amounts', 'category'];

    protected $fillable = ['scope_type', 'scope_id', 'scope_key', 'period', 'currency', 'percent', 'rollover', 'starts_on', 'ends_on', 'alert_thresholds', 'created_by'];

    protected $attributes = ['period' => self::MONTHLY, 'rollover' => false, 'alert_thresholds' => '[80,100]'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['percent' => 'integer', 'rollover' => 'boolean', 'alert_thresholds' => 'array'];
    }

    /**
     * The first one first.
     *
     * @return HasMany<BudgetAmount, $this>
     */
    public function amounts(): HasMany
    {
        return $this->hasMany(BudgetAmount::class)->orderBy('starts_on');
    }

    /**
     * Only of one with the scope `category`. The id of another scope is found in no category.
     *
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'scope_id');
    }

    public function isOfCategory(): bool
    {
        return $this->scope_type === self::CATEGORY;
    }

    public function isTotal(): bool
    {
        return $this->period === self::TOTAL;
    }

    public function firstMonth(): string
    {
        return Month::of($this->starts_on);
    }

    /** What it is in a month: the last amount that was set for it by then. */
    public function amountIn(string $month): Money
    {
        $row = $this->amounts->last(fn (BudgetAmount $row): bool => $row->starts_on <= Month::first($month)) ?? $this->amounts->firstOrFail();

        return Money::of($row->amount, (string) $this->currency);
    }

    /**
     * Without the targets of the groups, which nobody reads or changes one by one.
     *
     * @param  Builder<static>  $query
     */
    public function scopeOfScopes(Builder $query): void
    {
        $query->where('scope_type', '<>', self::GROUP);
    }

    /**
     * That run in this month or later.
     *
     * @param  Builder<static>  $query
     */
    public function scopeNotOverBefore(Builder $query, string $month): void
    {
        $query->where(fn (Builder $any) => $any->whereNull('ends_on')->orWhere('ends_on', '>=', Month::first($month)));
    }

    /**
     * That run in this month.
     *
     * @param  Builder<static>  $query
     */
    public function scopeIn(Builder $query, string $month): void
    {
        $query->where('starts_on', '<=', Month::last($month))->notOverBefore($month);
    }
}
