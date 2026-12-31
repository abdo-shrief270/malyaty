<?php

namespace App\Modules\Ai\Models;

use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * That a user agreed, to which version of the text, and when. One row for a user; gone when they take it back.
 *
 * @property string $id
 * @property string $user_id
 * @property int $version
 * @property Carbon $agreed_at
 */
class AiConsent extends Model
{
    use HasUlid;

    public $timestamps = false;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['version' => 'integer', 'agreed_at' => 'datetime'];
    }
}
