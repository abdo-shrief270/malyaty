<?php

namespace App\Modules\Transactions\Models;

use App\Modules\Categories\Models\Category;
use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A part of a transaction, with what it was for. The lines of a transaction add up to it exactly, in both currencies.
 *
 * It has no visibility of its own: a report over lines joins the transaction and reads that through `visibleTo`.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $transaction_id
 * @property int $position
 * @property string|null $category_id
 * @property int $amount minor units of the transaction's currency
 * @property int $base_amount minor units of the base currency
 * @property string|null $project_id
 * @property string|null $department_id
 * @property string|null $cost_center_id
 * @property string|null $note
 * @property Carbon $created_at
 * @property-read Category|null $category
 */
class TransactionLine extends Model
{
    use BelongsToWorkspace, HasUlid;

    /** What the owning modules resolve (Support\Dimensions). */
    public const array DIMENSIONS = ['project_id', 'department_id', 'cost_center_id'];

    public const int MAX_NOTE = 500;

    protected $fillable = ['transaction_id', 'position', 'category_id', 'amount', 'base_amount', 'project_id', 'department_id', 'cost_center_id', 'note'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['position' => 'integer', 'amount' => 'integer', 'base_amount' => 'integer'];
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}
