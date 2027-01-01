<?php

namespace App\Modules\Zakat\Support;

use App\Modules\Accounts\Models\Account;
use App\Modules\Contacts\Models\Due;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Holdings\Models\Holding;
use App\Modules\Holdings\Support\HoldingWorth;
use App\Modules\Kernel\Entitlements\ModuleGate;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Scheduled\Support\OpenDebt;
use App\Modules\Zakat\Models\ZakatProfile;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Everything the acting member sees that can count for their zakat or be taken off, at what it is worth today. What counts is the default of the
 * contract (zakat.yaml, "How it is worked out"), and what their profile says against it.
 */
final class Wealth
{
    /** What is to pay within a year is owed now. */
    private const int MONTHS_AHEAD = 12;

    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly ExchangeRates $rates,
        private readonly HoldingWorth $worth,
        private readonly ModuleGate $modules,
        private readonly OpenDebt $debts,
    ) {}

    /**
     * @return list<Item> accounts, holdings, dues and what is paid in parts; what is worth nothing only when the member chose about it, so that the choice is not lost
     */
    public function of(ZakatProfile $profile): array
    {
        $userId = (string) $this->context->userId();
        $chosen = fn (string $type): array => array_keys($profile->rules[$type] ?? []);
        $accounts = $this->context->can('accounts.view')
            ? Account::query()->visibleTo($userId)->where(fn (Builder $any) => $any->where('current_balance_amount', '<>', 0)->orWhereIn('id', $chosen(Item::ACCOUNT)))->orderBy('sort')->orderBy('id')->get()->all() : [];
        $holdings = $this->context->can('holdings.view')
            ? Holding::query()->visibleTo($userId)->archived(false)->orderBy('name')->orderBy('id')->get()->all() : [];
        $this->worth->give($holdings);
        $dues = $this->context->can('dues.view') ? Due::query()->outstanding()->with('contact')->orderBy('id')->get()->all() : [];
        $debts = $this->context->can('scheduled.view') && $this->modules->enabled('scheduled') ? $this->debts->of($userId) : [];

        $today = $this->rates->today();
        $rates = $this->rates->against($this->context->requireWorkspace()->baseCurrency(), array_values(array_unique([...array_column($accounts, 'currency'), ...array_column($dues, 'currency'), ...array_column(array_column($debts, 'item'), 'currency')])), $today);
        $inBase = fn (Money $amount): ?Money => HoldingWorth::converted($amount, $rates[$amount->currency] ?? null);
        $soon = CarbonImmutable::parse($today, 'UTC')->addMonthsNoOverflow(self::MONTHS_AHEAD)->format('Y-m-d');
        $counts = fn (string $type, string $id, bool $byDefault): bool => $profile->rules[$type][$id] ?? $byDefault;

        $items = [];
        foreach ($accounts as $account) {
            $isOwed = $account->current_balance->isNegative();
            $byDefault = $isOwed || in_array($account->type, Account::SPENDABLE, true);
            $items[] = new Item(
                Item::ACCOUNT, $account->id, $account->name, $account->type, $isOwed ? 'owed_accounts' : 'accounts', $account->currency,
                $inBase($account->current_balance->absolute()), $isOwed, $byDefault, $counts(Item::ACCOUNT, $account->id, $byDefault),
            );
        }
        foreach ($holdings as $holding) {
            $worth = $holding->worth;
            if ($worth?->amount?->isZero() && ! isset($profile->rules[Item::HOLDING][$holding->id])) {
                continue;
            }
            $items[] = new Item(
                Item::HOLDING, $holding->id, $holding->name, $holding->type, $holding->type, $holding->currency,
                $worth?->base, false, $holding->is_zakatable, $counts(Item::HOLDING, $holding->id, $holding->is_zakatable),
                hasPrice: $worth?->amount !== null, grams: self::short($holding->grams), karat: $holding->karat,
            );
        }
        foreach ($dues as $due) {
            $isOwed = $due->direction === Due::PAYABLE;
            $byDefault = ! $isOwed || $due->due_on === null || $due->due_on <= $soon;
            $items[] = new Item(
                Item::DUE, $due->id, $due->title, $due->direction, $isOwed ? 'payables' : 'receivables', $due->currency,
                $inBase($due->remaining()), $isOwed, $byDefault, $counts(Item::DUE, $due->id, $byDefault), person: $due->contact->name, dueOn: $due->due_on,
            );
        }

        foreach ($debts as ['item' => $item, 'left' => $left, 'due' => $due, 'next_on' => $nextOn]) {
            // Of what they pay off, only what is to pay by today: the rest is paid over years. Of what others pay back to them, all that is left.
            $isOwed = $item->direction === ScheduledItem::OUTFLOW;
            $amount = $isOwed ? $due : $left;
            if ($amount > 0 || isset($profile->rules[Item::SCHEDULED][$item->id])) {
                $items[] = new Item(
                    Item::SCHEDULED, $item->id, $item->title, $item->kind, $isOwed ? 'payables' : 'receivables', $item->currency,
                    $inBase(Money::of($amount, $item->currency)), $isOwed, true, $counts(Item::SCHEDULED, $item->id, true), person: $item->contact?->name, dueOn: $nextOn,
                );
            }
        }

        return $items;
    }

    private static function short(?string $grams): ?string
    {
        return $grams === null ? null : rtrim(rtrim($grams, '0'), '.');
    }
}
