<?php

namespace App\Modules\Holdings\Support;

use App\Modules\Categories\Models\Category;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Holdings\Models\Holding;
use App\Modules\Kernel\Entitlements\ModuleGate;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Scheduled\Actions\CreateScheduledItem;
use App\Modules\Scheduled\Actions\DeleteScheduledItem;
use App\Modules\Scheduled\Actions\UpdateScheduledItem;
use App\Modules\Scheduled\Models\ScheduledItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;

/**
 * Keeps the scheduled income of a holding the same as what the holding pays: made, changed and ended with it. It is called inside the
 * transaction that holds the holding. What was recorded already stays.
 *
 * A plan is changed while `scheduled` is off too, so that it is right when the module comes back.
 */
final class PayoutPlan
{
    public const string PLANNED = 'planned';

    public const string NOT_PLANNED = 'not_planned';

    public const string INCOMPLETE = 'incomplete';

    public const string MODULE_OFF = 'module_off';

    /** How far ahead something planned may begin (Scheduled\Support\ItemInput). */
    private const int YEARS_AHEAD = 10;

    public function __construct(
        private readonly CreateScheduledItem $create,
        private readonly UpdateScheduledItem $update,
        private readonly DeleteScheduledItem $delete,
        private readonly ExchangeRates $rates,
        private readonly ModuleGate $modules,
        private readonly WorkspaceContext $context,
    ) {}

    /**
     * @param  bool|null  $isWanted  null leaves it at what there is
     */
    public function follow(Holding $holding, ?bool $isWanted): void
    {
        $item = $this->item($holding);
        if ($item === null && $holding->scheduled_item_id !== null) {
            if (ScheduledItem::query()->whereKey($holding->scheduled_item_id)->exists()) {
                // The account is somebody's private one by now, and the plan with it.
                return;
            }
            $holding->scheduled_item_id = null;
        }

        $plan = $isWanted ?? $item !== null ? $this->plan($holding, $item) : null;
        if ($plan === null) {
            if ($item !== null) {
                $holding->scheduled_item_id = null;
                $holding->save();
                $this->delete->handle($item);
            }
        } elseif ($item !== null) {
            $this->change($item, $plan);
        } elseif ($this->modules->enabled('scheduled') && Gate::allows('create', ScheduledItem::class)) {
            $holding->scheduled_item_id = $this->create->handle([...$plan, 'kind' => 'recurring_income', 'posting_mode' => ScheduledItem::CONFIRM, 'category_id' => self::category()])->id;
        }
        $holding->save();
    }

    /** The scheduled item, when the acting member sees it. */
    public function item(Holding $holding): ?ScheduledItem
    {
        return $holding->scheduled_item_id === null ? null : ScheduledItem::query()->visibleTo((string) $this->context->userId())->find($holding->scheduled_item_id);
    }

    /** `payout.status` in the contract. */
    public function statusOf(Holding $holding, bool $hasItem): string
    {
        return match (true) {
            ! $hasItem && $this->plan($holding, null) === null => self::INCOMPLETE,
            ! $this->modules->enabled('scheduled') => self::MODULE_OFF,
            default => $hasItem ? self::PLANNED : self::NOT_PLANNED,
        };
    }

    /**
     * What the scheduled item should say, or null when there is nothing to plan.
     *
     * @return array{title: string, amount: Money, account_id: string, schedule: array{frequency: string, starts_on: string, ends_on: string|null}}|null
     */
    private function plan(Holding $holding, ?ScheduledItem $item): ?array
    {
        $amount = Payout::amount($holding);
        if ($amount === null || $holding->payout_account_id === null) {
            return null;
        }
        // Once, at the end, is a year's rhythm with one day.
        $frequency = $holding->payout_frequency === Holding::AT_END ? 'yearly' : (string) $holding->payout_frequency;
        $today = $this->rates->today();
        if ($item !== null && $item->frequency === $frequency && $item->interval === 1 && Payout::paysOn($holding, $item->starts_on)) {
            $start = $item->starts_on;
        } else {
            // A payout that is recorded or waits to be confirmed already is not planned again.
            $taken = $item?->occurrences()->whereNotNull('transaction_id')->max('due_on');
            $from = is_string($taken) ? max($today, CarbonImmutable::parse($taken, 'UTC')->addDay()->format('Y-m-d')) : $today;
            $start = Payout::next($holding, $from);
        }
        $end = $holding->ended_on !== null && ($holding->matures_on === null || $holding->ended_on < $holding->matures_on) ? $holding->ended_on : $holding->matures_on;
        if ($start === null || ($end !== null && $end < $start) || $start > CarbonImmutable::parse($today, 'UTC')->addYears(self::YEARS_AHEAD)->format('Y-m-d')) {
            return null;
        }

        return ['title' => $holding->name, 'amount' => $amount, 'account_id' => $holding->payout_account_id, 'schedule' => ['frequency' => $frequency, 'starts_on' => $start, 'ends_on' => $end]];
    }

    /**
     * @param  array{title: string, amount: Money, account_id: string, schedule: array{frequency: string, starts_on: string, ends_on: string|null}}  $plan
     */
    private function change(ScheduledItem $item, array $plan): void
    {
        $is = ['title' => $item->title, 'amount' => $item->amount, 'account_id' => $item->account_id, 'schedule' => ['frequency' => $item->frequency, 'starts_on' => $item->starts_on, 'ends_on' => $item->ends_on]];
        $changes = array_filter($plan, fn (mixed $value, string $field): bool => $value != $is[$field], ARRAY_FILTER_USE_BOTH);
        if ($changes !== []) {
            $this->update->handle($item, $changes);
        }
    }

    /** "Certificates and savings returns", while the workspace has it. */
    private static function category(): ?string
    {
        return Category::query()->where('default_key', 'savings_returns')->where('is_archived', false)->first()?->id;
    }
}
