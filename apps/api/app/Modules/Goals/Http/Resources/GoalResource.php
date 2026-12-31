<?php

namespace App\Modules\Goals\Http\Resources;

use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Goals\Models\Goal;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * `Goal` in the contract. Build it from load().
 *
 * @mixin Goal
 */
final class GoalResource extends JsonResource
{
    /**
     * With all it needs, and the account only when the acting member may see it.
     *
     * @param  Builder<Goal>  $goals
     * @return Builder<Goal>
     */
    public static function load(Builder $goals): Builder
    {
        return $goals->withSaved()->with(['account' => fn ($account) => $account->visibleTo((string) app(WorkspaceContext::class)->userId())]);
    }

    public static function one(string $id): self
    {
        return new self(self::load(Goal::query())->findOrFail($id));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $saved = (int) $this->saved;
        $missing = max($this->target_amount - $saved, 0);
        $monthsLeft = $this->monthsLeft();

        return [
            'id' => $this->id,
            'name' => $this->name,
            'status' => $this->status,
            'target' => $this->resource->target(),
            'saved' => Money::of($saved, $this->currency),
            'missing' => Money::of($missing, $this->currency),
            'percent' => (int) bcdiv(bcmul((string) $saved, '100', 0), (string) $this->target_amount, 0),
            'target_on' => $this->target_on,
            'months_left' => $monthsLeft,
            // Rounded up, so that it is there in the last month and not a pound short.
            'suggested_monthly' => $monthsLeft === null ? null : Money::of(intdiv($missing + $monthsLeft, $monthsLeft + 1), $this->currency),
            'account' => $this->account?->only(['id', 'name']),
            'can' => [
                'update' => Gate::allows('update', $this->resource),
                'delete' => Gate::allows('delete', $this->resource),
                'contribute' => $this->status !== Goal::ARCHIVED && Gate::allows('contribute', $this->resource),
            ],
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }

    private function monthsLeft(): ?int
    {
        if ($this->target_on === null) {
            return null;
        }
        [$today, $last] = [CarbonImmutable::parse(app(ExchangeRates::class)->today(), 'UTC'), CarbonImmutable::parse($this->target_on, 'UTC')];

        return max(($last->year - $today->year) * 12 + $last->month - $today->month, 0);
    }
}
