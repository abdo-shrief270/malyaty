<?php

namespace App\Modules\Kernel\Idempotency;

use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;

/**
 * @property string $id
 * @property string $scope
 * @property string $request_hash
 * @property int|null $response_status
 * @property string|null $response_body
 */
final class IdempotencyKey extends Model
{
    use HasUlid, Prunable;

    public const null UPDATED_AT = null;

    /** How long a key keeps answering with the first response. */
    public const int HOURS_KEPT = 24;

    protected $guarded = [];

    /**
     * @return Builder<self>
     */
    public function prunable(): Builder
    {
        return self::query()->where('created_at', '<', now()->subHours(self::HOURS_KEPT));
    }
}
