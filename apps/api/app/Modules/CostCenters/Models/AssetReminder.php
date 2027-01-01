<?php

namespace App\Modules\CostCenters\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyCast;
use App\Modules\Scheduled\Models\ScheduledItem;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Something to be done to a cost center by a day, by an odometer reading or by whichever comes first. Everybody reads it.
 * Written only by this module's Actions. How near it is follows from today and the last reading: see withOdometer().
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $cost_center_id
 * @property string $title
 * @property string|null $due_on Y-m-d
 * @property int|null $due_odometer
 * @property int|null $repeat_months
 * @property int|null $repeat_distance
 * @property Money|null $amount what it is going to cost: a note, never counted
 * @property string|null $currency
 * @property string|null $scheduled_item_id
 * @property string $status
 * @property string|null $last_done_on Y-m-d
 * @property int|null $last_done_odometer
 * @property string|null $snoozed_until Y-m-d
 * @property Carbon|null $announced_at
 * @property string|null $created_by
 * @property Carbon $created_at
 * @property-read CostCenter $costCenter
 * @property-read ScheduledItem|null $scheduledItem
 * @property-read int|null $last_odometer
 */
class AssetReminder extends Model
{
    use BelongsToWorkspace, HasUlid;

    public const string ACTIVE = 'active';

    public const string DONE = 'done';

    public const string COMING = 'coming';

    public const string DUE = 'due';

    public const string LATE = 'late';

    public const string SNOOZED = 'snoozed';

    /** Of one cost center. The list is not paged, so it has an end. */
    public const int MAX_PER_COST_CENTER = 50;

    /** How far is a day, to say which of 1,250 km and three weeks comes first. */
    private const int DISTANCE_A_DAY = 40;

    protected $fillable = [
        'cost_center_id', 'title', 'due_on', 'due_odometer', 'repeat_months', 'repeat_distance', 'amount', 'currency', 'scheduled_item_id',
        'status', 'last_done_on', 'last_done_odometer', 'snoozed_until', 'announced_at', 'created_by',
    ];

    /** The item can become private later. */
    protected $hidden = ['scheduled_item_id', 'announced_at'];

    protected $attributes = ['status' => self::ACTIVE];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'due_odometer' => 'integer', 'repeat_months' => 'integer', 'repeat_distance' => 'integer', 'amount' => MoneyCast::class.':amount',
            'last_done_odometer' => 'integer', 'announced_at' => 'datetime', 'last_odometer' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<CostCenter, $this>
     */
    public function costCenter(): BelongsTo
    {
        return $this->belongsTo(CostCenter::class);
    }

    /**
     * @return BelongsTo<ScheduledItem, $this>
     */
    public function scheduledItem(): BelongsTo
    {
        return $this->belongsTo(ScheduledItem::class);
    }

    /**
     * With the last reading of its cost center, which every question below needs.
     *
     * @param  Builder<static>  $query
     */
    public function scopeWithOdometer(Builder $query): void
    {
        $query->select('asset_reminders.*')->leftJoinLateral(AssetLog::lastReadingOf('asset_reminders.cost_center_id'), 'readings')->addSelect('readings.last_odometer');
    }

    /**
     * What is due or late, whether it was put off or not. After withOdometer().
     *
     * @param  Builder<static>  $query
     */
    public function scopeReached(Builder $query, string $today): void
    {
        $query->where('status', self::ACTIVE)->where(fn (Builder $any) => $any->where('due_on', '<=', $today)->orWhereColumn('due_odometer', '<=', 'readings.last_odometer'));
    }

    /**
     * Not put off, or not any more.
     *
     * @param  Builder<static>  $query
     */
    public function scopeAwake(Builder $query, string $today): void
    {
        $query->where(fn (Builder $any) => $any->whereNull('snoozed_until')->orWhere('snoozed_until', '<=', $today));
    }

    /**
     * What is done comes last. After withOdometer().
     *
     * @param  Builder<static>  $query
     */
    public function scopeNearestFirst(Builder $query, string $today): void
    {
        // Both leave out what is null, and null comes last.
        $query->orderByRaw("asset_reminders.status = 'done'")
            ->orderByRaw(
                'greatest(least(due_on - ?::date, ceil((due_odometer - readings.last_odometer)::numeric / ?)), case when snoozed_until > ?::date then snoozed_until - ?::date end)',
                [$today, self::DISTANCE_A_DAY, $today, $today],
            )
            ->orderBy('asset_reminders.id');
    }

    public function state(string $today): string
    {
        $daysLeft = $this->daysLeft($today);
        $distanceLeft = $this->distanceLeft();

        return match (true) {
            $this->status === self::DONE => self::DONE,
            $this->isSnoozed($today) => self::SNOOZED,
            $daysLeft !== null && $daysLeft < 0, $distanceLeft !== null && $distanceLeft < 0 => self::LATE,
            $daysLeft === 0, $distanceLeft === 0 => self::DUE,
            default => self::COMING,
        };
    }

    public function isSnoozed(string $today): bool
    {
        return $this->snoozed_until !== null && $this->snoozed_until > $today;
    }

    /** Null without a day, or when it is done. */
    public function daysLeft(string $today): ?int
    {
        return $this->due_on === null || $this->status === self::DONE ? null
            : (int) CarbonImmutable::parse($today, 'UTC')->diffInDays(CarbonImmutable::parse($this->due_on, 'UTC'));
    }

    /** Null without an odometer to reach, when none is known, or when it is done. */
    public function distanceLeft(): ?int
    {
        return $this->due_odometer === null || $this->last_odometer === null || $this->status === self::DONE ? null : $this->due_odometer - $this->last_odometer;
    }
}
