<?php

namespace App\Modules\Zakat\Support;

use App\Modules\Accounts\Models\Account;
use App\Modules\Contacts\Models\Due;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Holdings\Models\Holding;
use App\Modules\Holdings\Support\HoldingWorth;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Zakat\Models\ZakatProfile;
use Carbon\CarbonImmutable;

/**
 * Everything the acting member sees that can count for their zakat or be taken off, at what it is worth today. What counts is the default of the
 * contract (zakat.yaml, "How it is worked out"), and what their profile says against it.
 */
final class Wealth
{
    /** What is to pay within a year is owed now. */
    private const int MONTHS_AHEAD = 12;

    public function __construct(private readonly WorkspaceContext $context, private readonly ExchangeRates $rates, private readonly HoldingWorth $worth) {}

    /**
     * @return list<Item> accounts, holdings and dues, what is worth nothing left out
     */
    public function of(ZakatProfile $profile): array
    {
        $userId = (string) $this->context->userId();
        $accounts = $this->context->can('accounts.view')
            ? Account::query()->visibleTo($userId)->where('current_balance_amount', '<>', 0)->orderBy('sort')->orderBy('id')->get()->all() : [];
        $holdings = $this->context->can('holdings.view')
            ? Holding::query()->visibleTo($userId)->archived(false)->orderBy('name')->orderBy('id')->get()->all() : [];
        $this->worth->give($holdings);
        $dues = $this->context->can('dues.view') ? Due::query()->outstanding()->with('contact')->orderBy('id')->get()->all() : [];

        $today = $this->rates->today();
        $rates = $this->rates->against($this->context->requireWorkspace()->baseCurrency(), array_values(array_unique([...array_column($accounts, 'currency'), ...array_column($dues, 'currency')])), $today);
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
            if ($worth?->amount?->isZero()) {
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

        return $items;
    }

    private static function short(?string $grams): ?string
    {
        return $grams === null ? null : rtrim(rtrim($grams, '0'), '.');
    }
}
