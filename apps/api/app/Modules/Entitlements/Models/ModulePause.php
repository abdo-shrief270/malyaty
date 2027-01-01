<?php

namespace App\Modules\Entitlements\Models;

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A module that a super-admin stopped for everybody, because something is wrong with it. People cannot reach it until the row
 * is gone; its jobs and listeners go on. Written by the Admin module.
 *
 * @property string $id
 * @property string $module_key
 * @property string|null $message_ar
 * @property string|null $message_en
 * @property string|null $paused_by
 * @property Carbon $paused_at
 * @property-read User|null $pausedBy
 */
class ModulePause extends Model
{
    use HasUlid;

    public $timestamps = false;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['paused_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function pausedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paused_by')->withTrashed();
    }

    /** What people read, in the language or in the one of the request. */
    public function message(?string $locale = null): string
    {
        $locale ??= app()->getLocale();

        return ($locale === 'ar' ? $this->message_ar : $this->message_en) ?? (string) __('kernel::errors.module_paused', locale: $locale);
    }
}
