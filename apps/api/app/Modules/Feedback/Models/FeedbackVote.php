<?php

namespace App\Modules\Feedback\Models;

use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One person wants one idea.
 *
 * @property string $id
 * @property string $item_id
 * @property string $user_id
 * @property Carbon $created_at
 * @property-read FeedbackItem $item
 */
class FeedbackVote extends Model
{
    use HasUlid;

    public const null UPDATED_AT = null;

    protected $fillable = ['item_id', 'user_id'];

    /**
     * @return BelongsTo<FeedbackItem, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(FeedbackItem::class, 'item_id');
    }
}
