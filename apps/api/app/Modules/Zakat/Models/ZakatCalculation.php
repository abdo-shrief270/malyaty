<?php

namespace App\Modules\Zakat\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use App\Modules\Kernel\Money\Money;
use App\Modules\Zakat\Models\Concerns\OfOneMember;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * The zakat of a year of one member, with the figures of the day it was worked out. Read it through `of($user)`, always.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $owner_user_id
 * @property string $calculated_on Y-m-d
 * @property string $due_on Y-m-d
 * @property string $calendar
 * @property string $nisab_basis
 * @property string $currency
 * @property int $zakatable_amount
 * @property int $nisab_amount
 * @property int $due_amount
 * @property array{counted: list<array{kind: string, count: int, amount: int}>, deducted: list<array{kind: string, count: int, amount: int}>} $breakdown
 * @property Carbon $created_at
 * @property-read Collection<int, ZakatPayment> $payments
 */
class ZakatCalculation extends Model
{
    use BelongsToWorkspace, HasUlid, OfOneMember;

    /** In days, of the shorter hijri one. */
    private const int HALF_A_YEAR = 177;

    protected $fillable = ['owner_user_id', 'calculated_on', 'due_on', 'calendar', 'nisab_basis', 'currency', 'zakatable_amount', 'nisab_amount', 'due_amount', 'breakdown'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['zakatable_amount' => 'integer', 'nisab_amount' => 'integer', 'due_amount' => 'integer', 'breakdown' => 'array'];
    }

    /**
     * The one of the year that a day ends, the nearest first. Its own day can be another one: the calendar of the profile, or the day the
     * year began, was changed since. The days of two years are never closer than twice as far.
     *
     * @param  Builder<static>  $query
     */
    public function scopeNear(Builder $query, string $day): void
    {
        $date = CarbonImmutable::parse($day, 'UTC');
        $query->whereBetween('due_on', [$date->subDays(self::HALF_A_YEAR)->format('Y-m-d'), $date->addDays(self::HALF_A_YEAR)->format('Y-m-d')])->orderByRaw('abs(due_on - ?::date)', [$day])->orderBy('due_on');
    }

    /**
     * With their transactions, whoever may see those by now.
     *
     * @return HasMany<ZakatPayment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(ZakatPayment::class, 'calculation_id')->chaperone('calculation')->whereHas('transaction')->with('transaction')->orderBy('id');
    }

    public function money(int $amount): Money
    {
        return Money::of($amount, $this->currency);
    }

    /** What the payments that count come to. */
    public function paid(): Money
    {
        return $this->sum(fn (ZakatPayment $payment): bool => $payment->counts());
    }

    /** What is recorded and waits for an approval. */
    public function waiting(): Money
    {
        return $this->sum(fn (ZakatPayment $payment): bool => $payment->stands() && ! $payment->counts());
    }

    public function left(): Money
    {
        return $this->money(max($this->due_amount - $this->paid()->amount, 0));
    }

    /**
     * @param  callable(ZakatPayment): bool  $which
     */
    private function sum(callable $which): Money
    {
        return $this->money((int) $this->payments->filter($which)->sum(fn (ZakatPayment $payment): int => $payment->known()['base_amount']));
    }
}
