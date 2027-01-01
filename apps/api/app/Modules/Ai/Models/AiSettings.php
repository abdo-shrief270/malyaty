<?php

namespace App\Modules\Ai\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What a super-admin decided about Claude for everybody: one row, or none as long as nobody changed anything. Written only
 * by Actions\ChangeAiSettings, and the two months by Support\AiBudget.
 *
 * @property bool $is_enabled
 * @property int|null $monthly_limit_micros millionths of a US dollar; null is no limit
 * @property string|null $warned_for the month ("2026-12") the email at 80% was sent for
 * @property string|null $stopped_for the same for the email at the limit
 * @property string|null $updated_by
 * @property Carbon|null $updated_at
 */
class AiSettings extends Model
{
    public const null CREATED_AT = null;

    protected $table = 'ai_settings';

    public $incrementing = false;

    protected $guarded = [];

    protected $attributes = ['is_enabled' => true, 'monthly_limit_micros' => null];

    /** Read fresh every time: a stop counts at once. */
    public static function current(): self
    {
        return self::query()->first() ?? new self;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_enabled' => 'boolean', 'monthly_limit_micros' => 'integer'];
    }
}
