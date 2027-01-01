<?php

namespace App\Modules\CostCenters\Support;

use App\Modules\CostCenters\Models\AssetLog;
use App\Modules\CostCenters\Models\AssetReminder;
use App\Modules\CostCenters\Models\CostCenter;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Http\Errors\ApiException;
use Illuminate\Database\Eloquent\Builder;

/**
 * What the Actions on logs and reminders share: the turn at a cost center, and the readings of its odometer, which never go
 * down from one day to the next.
 */
final class LogBook
{
    public function __construct(private readonly ExchangeRates $rates) {}

    public function today(): string
    {
        return $this->rates->today();
    }

    /**
     * Takes the turn at a cost center until the transaction ends, so that two logs never miss each other. Entries that are
     * being recorded on it do not wait for this, and deleting it does. After it no account and no transaction is locked.
     */
    public function takeTurn(string $costCenterId): CostCenter
    {
        return CostCenter::query()->lock('for no key update')->findOrFail($costCenterId);
    }

    /** The same for something new. */
    public function takeTurnForNew(string $costCenterId): CostCenter
    {
        $costCenter = $this->takeTurn($costCenterId);

        return $costCenter->is_archived ? throw Refused::conflict('cost_center_is_archived') : $costCenter;
    }

    public function ensureHasHappened(string $day, string $field): void
    {
        if ($day > $this->today()) {
            throw Refused::field($field, 'day_has_not_come');
        }
    }

    /** What a log has to be as a whole, before it is stored. Within the turn. */
    public function ensureFits(AssetLog $log): void
    {
        $this->ensureHasHappened($log->logged_on, 'logged_on');
        if ($log->odometer === null && $log->fuel_liters === null) {
            throw Refused::field('odometer', 'log_is_empty');
        }
        if ($log->is_full_tank && $log->fuel_liters === null) {
            throw Refused::field('is_full_tank', 'full_tank_needs_fuel');
        }
        // One that stays fits still.
        if ($log->odometer !== null && $log->isDirty(['odometer', 'logged_on'])) {
            $this->ensureReadingFits($log->cost_center_id, $log->logged_on, $log->odometer, $log->exists ? $log->id : null);
        }
    }

    /** Refuses a reading below one of an earlier day, or above one of a later day. Those of the same day can be in any order. */
    public function ensureReadingFits(string $costCenterId, string $day, int $odometer, ?string $exceptLogId = null): void
    {
        $readings = fn (): Builder => $this->readings($costCenterId)->when($exceptLogId !== null, fn (Builder $others) => $others->whereKeyNot($exceptLogId));
        $before = $readings()->where('logged_on', '<', $day)->orderByDesc('logged_on')->orderByDesc('odometer')->first();
        if ($before !== null && $odometer < $before->odometer) {
            throw self::doesNotFit($before, 'odometer_below_earlier');
        }
        $after = $readings()->where('logged_on', '>', $day)->orderBy('logged_on')->orderBy('odometer')->first();
        if ($after !== null && $odometer > $after->odometer) {
            throw self::doesNotFit($after, 'odometer_above_later');
        }
    }

    /** The last one known on that day. */
    public function readingOn(string $costCenterId, string $day): ?int
    {
        return $this->readings($costCenterId)->where('logged_on', '<=', $day)->orderByDesc('logged_on')->orderByDesc('odometer')->first()?->odometer;
    }

    /**
     * After a reading was corrected or taken away: a reminder that was announced because of it is announced again when its
     * odometer is really reached. Within the turn.
     */
    public function forgetAnnouncements(string $costCenterId): void
    {
        // Locked first: one that is being announced right now is seen only after that.
        $ids = AssetReminder::query()->where('cost_center_id', $costCenterId)->whereNotNull('due_odometer')->orderBy('id')->lock('for no key update')->pluck('id');
        AssetReminder::query()->whereKey($ids)->whereNotNull('announced_at')
            ->whereNotIn('id', AssetReminder::query()->withOdometer()->reached($this->today())->select('asset_reminders.id'))
            ->update(['announced_at' => null]);
    }

    /**
     * @return Builder<AssetLog>
     */
    private function readings(string $costCenterId): Builder
    {
        return AssetLog::query()->where('cost_center_id', $costCenterId)->whereNotNull('odometer');
    }

    private static function doesNotFit(AssetLog $neighbour, string $message): ApiException
    {
        return Refused::field('odometer', $message, ['odometer' => number_format((int) $neighbour->odometer), 'day' => $neighbour->logged_on], [
            'neighbour' => ['logged_on' => $neighbour->logged_on, 'odometer' => $neighbour->odometer],
        ]);
    }
}
