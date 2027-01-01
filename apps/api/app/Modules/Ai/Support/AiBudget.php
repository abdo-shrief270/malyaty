<?php

namespace App\Modules\Ai\Support;

use App\Modules\Admin\Support\SuperAdmins;
use App\Modules\Ai\Models\AiSettings;
use App\Modules\Ai\Notifications\AiLimitEmail;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Support\WebLink;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Whether Claude answers anybody at all: a super-admin can switch it off, and set what it may cost in a month. A soft
 * limit: calls that are on their way finish, so the month can end a little above it.
 */
final class AiBudget
{
    public const string OFF = 'off';

    public const string LIMIT = 'limit';

    /** Per cent of the limit at which the super-admins get the first email. */
    private const int WARN_AT = 80;

    /** Seconds the sum of the month may be old. It is also new after every call. */
    private const int REMEMBERED = 60;

    /** `off`, `limit`, or null when Claude answers. */
    public function pausedBecause(): ?string
    {
        $settings = AiSettings::current();
        if (! $settings->is_enabled) {
            return self::OFF;
        }
        if ($settings->monthly_limit_micros === null) {
            return null;
        }
        $month = AiMonth::current();
        $spent = (int) Cache::remember(self::cacheKey($month), self::REMEMBERED, fn (): int => $month->spent()['counted']);

        return $spent >= $settings->monthly_limit_micros ? self::LIMIT : null;
    }

    /** What the limit counts for the running month, when it is more than what is known to have been spent. */
    public function countedInstead(): ?int
    {
        ['known' => $known, 'counted' => $counted] = AiMonth::current()->spent();

        return $counted === $known ? null : $counted;
    }

    /** @throws AiFailed */
    public function ensureOpen(): void
    {
        if ($this->pausedBecause() !== null) {
            throw new AiFailed(AiFailed::PAUSED);
        }
    }

    /**
     * After every call, and after the limit changed: writes to the super-admins when the month reached 80% or all of it,
     * once each. It never stands in the way of what it is called after.
     */
    public function watch(): void
    {
        try {
            $limit = AiSettings::current()->monthly_limit_micros;
            if ($limit === null) {
                return;
            }
            $month = AiMonth::current();
            $spent = $month->spent()['counted'];
            Cache::put(self::cacheKey($month), $spent, self::REMEMBERED);

            $isReached = $spent >= $limit;
            if ($isReached || $spent * 100 >= $limit * self::WARN_AT) {
                DB::transaction(fn () => $this->tell($month, $limit, $spent, $isReached));
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function tell(AiMonth $month, int $limit, int $spent, bool $isReached): void
    {
        // One statement decides, so of two calls at the same moment one writes. Not for a limit that was changed meanwhile.
        $isFirst = AiSettings::query()->toBase()
            ->where('monthly_limit_micros', $limit)
            ->whereRaw(($isReached ? 'stopped_for' : 'warned_for').' is distinct from ?', [$month->key])
            ->update(['warned_for' => $month->key, ...($isReached ? ['stopped_for' => $month->key] : [])]);
        if ($isFirst === 0) {
            return;
        }

        foreach (User::query()->whereNotNull(SuperAdmins::COLUMN)->orderBy('id')->get() as $admin) {
            $admin->notify(new AiLimitEmail(WebLink::to('/admin/ai', $admin->locale), $isReached, $spent, $limit));
        }
    }

    private static function cacheKey(AiMonth $month): string
    {
        return 'ai:spent:'.$month->key;
    }
}
