<?php

namespace App\Modules\Holdings\Support;

use App\Modules\Accounts\Models\Account;
use App\Modules\Categories\Models\Category;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Holdings\Models\Holding;
use App\Modules\Kernel\Entitlements\ModuleGate;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Scheduled\Actions\CreateScheduledItem;
use App\Modules\Scheduled\Actions\DeleteScheduledItem;
use App\Modules\Scheduled\Actions\SkipOccurrence;
use App\Modules\Scheduled\Actions\UpdateScheduledItem;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Scheduled\Models\ScheduledOccurrence;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Support\PermissionResolver;
use App\Modules\Transactions\Support\TransactionBook;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * Keeps the scheduled income of a holding the same as what the holding pays: made, changed and ended with it. It is called inside the
 * transaction that holds the holding. What was recorded already stays, and only what became another in the holding is changed in the plan:
 * what somebody set at the plan itself is theirs.
 *
 * A plan is changed while `scheduled` is off too, so that it is right when the module comes back. Whoever changes it needs the rights on
 * scheduled items that it takes there. When the account was hidden, the plan went with it to the owner of the account: it still follows, and
 * nobody else is told.
 *
 * @phpstan-type Plan array{title: string, amount: Money, account_id: string, schedule: array{frequency: string, starts_on: string, ends_on: string|null}}
 */
final class PayoutPlan
{
    public const string PLANNED = 'planned';

    public const string NOT_PLANNED = 'not_planned';

    public const string INCOMPLETE = 'incomplete';

    public const string MODULE_OFF = 'module_off';

    /** It was sold, or its last day has passed. */
    public const string ENDED = 'ended';

    /** How far ahead something planned may begin (Scheduled\Support\ItemInput). */
    private const int YEARS_AHEAD = 10;

    public function __construct(
        private readonly CreateScheduledItem $create,
        private readonly UpdateScheduledItem $update,
        private readonly DeleteScheduledItem $delete,
        private readonly SkipOccurrence $skip,
        private readonly TransactionBook $transactions,
        private readonly ExchangeRates $rates,
        private readonly ModuleGate $modules,
        private readonly WorkspaceContext $context,
        private readonly PermissionResolver $permissions,
    ) {}

    /**
     * @param  bool|null  $isWanted  null leaves it at what there is
     * @param  Holding|null  $before  as it was until now
     */
    public function follow(Holding $holding, ?bool $isWanted, ?Holding $before = null): void
    {
        $item = $holding->scheduled_item_id === null ? null : ScheduledItem::query()->find($holding->scheduled_item_id);
        if ($item === null || ($before?->isPrivate() && ! $item->isPrivate())) {
            // Somebody deleted it, or took it to an account that everybody sees. Nothing about a private holding is written there.
            $holding->scheduled_item_id = $item = null;
        }
        if ($holding->isPrivate()) {
            // Held, so that nobody shares it meanwhile.
            $holding->setRelation('payoutAccount', Account::query()->whereKey($holding->payout_account_id)->lock('for key share')->first());
        }
        if ($item === null || $item->isVisibleTo((string) $this->context->userId())) {
            $this->keep($holding, $item, $isWanted, $before, isAsked: true);
        } else {
            $this->asOwnerOf($item, fn () => $this->keep($holding, $item, $isWanted, $before, isAsked: false));
        }
    }

    /** What private holdings have planned on an account that everybody is going to see now. The holding may stay as it is: the plan is gone, and it can be planned anew. */
    public function dropOn(string $accountId): void
    {
        // Every one, whoever asks: no visibleTo().
        $items = ScheduledItem::query()->whereKey(Holding::query()->where('payout_account_id', $accountId)->where('visibility', Holding::VISIBILITY_PRIVATE)->whereNotNull('scheduled_item_id')->pluck('scheduled_item_id'))
            ->where('account_id', $accountId)->orderBy('id')->get();
        $this->transactions->together(function () use ($items): void {
            // All of them before the first one takes the turn.
            $this->transactions->lock(array_values(ScheduledOccurrence::query()->whereIn('scheduled_item_id', $items->modelKeys())->recorded()->where('status', ScheduledOccurrence::OPEN)->pluck('transaction_id')->all()));
            $items->each($this->delete->handle(...));
        });
    }

    private function keep(Holding $holding, ?ScheduledItem $item, ?bool $isWanted, ?Holding $before, bool $isAsked): void
    {
        $plan = $isWanted ?? $item !== null ? $this->plan($holding, $item) : null;
        if ($plan === null) {
            if ($item !== null) {
                $this->ensureMay('delete', $isAsked);
                $holding->scheduled_item_id = null;
                $holding->save();
                $this->delete->handle($item);
            }
        } elseif ($item !== null) {
            $this->change($item, $plan, $before === null ? null : $this->plan($before, $item), $isAsked);
        } elseif ($this->modules->enabled('scheduled') && Gate::allows('create', ScheduledItem::class)) {
            $holding->scheduled_item_id = $this->create->handle([...$plan, 'kind' => 'recurring_income', 'posting_mode' => ScheduledItem::CONFIRM, 'category_id' => self::category()])->id;
        }
        $holding->save();
    }

    private function ensureMay(string $action, bool $isAsked): void
    {
        // Whose plan it is follows from the holding, so only the rights of the role count. As in ScheduledItemPolicy.
        if ($isAsked && ! ($this->context->can('scheduled.'.$action) && ($action === 'delete' || $this->context->can('transactions.create')))) {
            throw ApiException::forbidden('forbidden', (string) __('holdings::errors.may_not_change_plan'));
        }
    }

    /** @param  Closure(): void  $work */
    private function asOwnerOf(ScheduledItem $item, Closure $work): void
    {
        $role = WorkspaceMember::query()->where('user_id', $item->owner_user_id)->where('status', WorkspaceMember::ACTIVE)->with('role.permissions')->first()?->role;
        if ($role === null) {
            return;
        }
        $this->context->runAs($this->context->requireWorkspace(), function () use ($item, $role, $work): void {
            $this->context->actingAs((string) $item->owner_user_id, $role->key, $this->permissions->for($role));
            $work();
        });
    }

    /** `payout.status` in the contract. */
    public function statusOf(Holding $holding, bool $hasItem): string
    {
        return match (true) {
            $holding->isArchived() || ($holding->matures_on !== null && $holding->matures_on < $this->rates->today()) => self::ENDED,
            ! $hasItem && $this->plan($holding, null) === null => self::INCOMPLETE,
            ! $this->modules->enabled('scheduled') => self::MODULE_OFF,
            default => $hasItem ? self::PLANNED : self::NOT_PLANNED,
        };
    }

    /**
     * What the scheduled item should say, or null when there is nothing to plan.
     *
     * @return Plan|null
     */
    private function plan(Holding $holding, ?ScheduledItem $item): ?array
    {
        $amount = Payout::amount($holding);
        // On an account that everybody sees, the plan of a private holding would tell them of it.
        if ($amount === null || $holding->payout_account_id === null || ($holding->isPrivate() && $holding->payoutAccount?->isPrivate() !== true)) {
            return null;
        }
        // Once, at the end, is a year's rhythm with one day.
        $frequency = $holding->payout_frequency === Holding::AT_END ? 'yearly' : (string) $holding->payout_frequency;
        $today = $this->rates->today();
        // A payout that is recorded or waits to be confirmed already is not planned again.
        $taken = $item?->occurrences()->whereNotNull('transaction_id')->max('due_on');
        $next = Payout::next($holding, is_string($taken) ? max($today, CarbonImmutable::parse($taken, 'UTC')->addDay()->format('Y-m-d')) : $today);
        // It goes on from its first day, unless it pays before that now.
        $goesOn = $item !== null && $item->frequency === $frequency && $item->interval === 1 && Payout::paysOn($holding, $item->starts_on) && ($next === null || $item->starts_on <= $next);
        $start = $goesOn ? $item->starts_on : $next;
        $end = $holding->ended_on !== null && ($holding->matures_on === null || $holding->ended_on < $holding->matures_on) ? $holding->ended_on : $holding->matures_on;
        if ($start === null || ($end !== null && $end < $start) || $start > CarbonImmutable::parse($today, 'UTC')->addYears(self::YEARS_AHEAD)->format('Y-m-d')) {
            return null;
        }

        return ['title' => $holding->name, 'amount' => $amount, 'account_id' => $holding->payout_account_id, 'schedule' => ['frequency' => $frequency, 'starts_on' => $start, 'ends_on' => $end]];
    }

    /**
     * @param  Plan  $plan
     * @param  Plan|null  $before  what the holding asked for until now
     */
    private function change(ScheduledItem $item, array $plan, ?array $before, bool $isAsked): void
    {
        $is = ['title' => $item->title, 'amount' => $item->amount, 'account_id' => $item->account_id, 'schedule' => ['frequency' => $item->frequency, 'starts_on' => $item->starts_on, 'ends_on' => $item->ends_on]];
        $changes = array_filter($plan, fn (mixed $value, string $field): bool => $value != $is[$field] && ($before === null || $value != $before[$field]), ARRAY_FILTER_USE_BOTH);
        if ($changes === []) {
            return;
        }
        $this->ensureMay('update', $isAsked);
        $this->transactions->together(function () use ($item, $plan, $changes): void {
            if (isset($changes['schedule']) && $plan['schedule']['ends_on'] !== null) {
                // What was due after the last day and is not confirmed yet was never paid.
                $after = $item->occurrences()->where('status', ScheduledOccurrence::OPEN)->where('due_on', '>', $plan['schedule']['ends_on'])
                    ->where(fn (Builder $late) => $late->whereNotNull('transaction_id')->orWhere('due_on', '<', $this->rates->today()))->orderBy('due_on')->get();
                $held = $this->transactions->lock(array_values(array_filter(array_column($after->all(), 'transaction_id'), is_string(...))));
                // One that somebody took to an account this member does not see stays, as when the plan is deleted.
                $after->filter(fn (ScheduledOccurrence $one): bool => $one->transaction_id === null || isset($held[$one->transaction_id]))->each($this->skip->handle(...));
            }
            $this->update->handle($item->refresh(), $changes);
        });
    }

    /** "Certificates and savings returns", while the workspace has it. */
    private static function category(): ?string
    {
        return Category::query()->where('default_key', 'savings_returns')->where('is_archived', false)->first()?->id;
    }
}
