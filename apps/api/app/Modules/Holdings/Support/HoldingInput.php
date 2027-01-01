<?php

namespace App\Modules\Holdings\Support;

use App\Modules\Accounts\Support\EntryAccounts;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Holdings\Models\Holding;
use App\Modules\Kernel\Money\Money;

/**
 * Puts what a request says into a holding, new or not, and holds the rules about how its fields fit together. It holds the account it
 * pays into, so it is called inside the transaction that writes the holding, with its visibility as it is going to be.
 *
 * @phpstan-type HoldingData array{type?: string, name?: string, visibility?: string, worth?: Money, grams?: numeric-string, karat?: int, purchase_amount?: Money|null, purchased_on?: string|null, is_zakatable?: bool, return_rate?: numeric-string|null, payout_frequency?: string|null, payout_amount?: Money|null, payout_account_id?: string|null, matures_on?: string|null, plan_payouts?: bool, is_archived?: bool, ended_on?: string}
 */
final class HoldingInput
{
    private const array OF_SAVINGS = ['return_rate', 'payout_frequency', 'payout_amount', 'payout_account_id', 'matures_on'];

    public function __construct(private readonly EntryAccounts $accounts, private readonly ExchangeRates $rates) {}

    /**
     * @param  HoldingData  $data  only what changes
     */
    public function give(Holding $holding, array $data): void
    {
        $this->ensureFitsType($holding, $data);
        foreach (['purchase_amount', 'payout_amount'] as $field) {
            if (array_key_exists($field, $data)) {
                $holding->setAttribute($field, $this->amount($holding, $data[$field], $field));
            }
        }
        // Written as the columns have them, so that the same number is no change.
        foreach (['grams', 'return_rate'] as $field) {
            if (array_key_exists($field, $data)) {
                $holding->setAttribute($field, $data[$field] === null ? null : bcadd($data[$field], '0', 4));
            }
        }
        $holding->fill(array_intersect_key($data, array_flip(['name', 'karat', 'purchased_on', 'is_zakatable', 'payout_frequency', 'matures_on'])));

        if ($holding->payout_frequency === null) {
            foreach (['payout_amount', 'payout_account_id'] as $field) {
                if (isset($data[$field])) {
                    throw Refused::field($field, 'needs_payout_frequency');
                }
            }
            $holding->fill(['payout_amount' => null, 'payout_account_id' => null]);
        } else {
            $this->account($holding, array_key_exists('payout_account_id', $data) ? $data['payout_account_id'] : $holding->payout_account_id);
        }
        $this->ensureDaysFit($holding);
    }

    /**
     * @param  HoldingData  $data
     */
    private function ensureFitsType(Holding $holding, array $data): void
    {
        $others = [...($holding->isGold() ? ['worth'] : ['grams', 'karat']), ...($holding->isSavings() ? [] : self::OF_SAVINGS)];
        foreach ($others as $field) {
            if (isset($data[$field])) {
                throw Refused::field($field, 'not_for_this_type');
            }
        }
        $needed = match (true) {
            $holding->isSavings() => array_key_exists('purchase_amount', $data) || ! $holding->exists ? ['purchase_amount'] : [],
            $holding->exists => [],
            $holding->isGold() => ['grams', 'karat'],
            default => ['worth'],
        };
        foreach ($needed as $field) {
            if (! isset($data[$field])) {
                throw Refused::field($field, 'needed_for_this_type');
            }
        }
    }

    private function amount(Holding $holding, ?Money $amount, string $field): ?int
    {
        if ($amount !== null && $amount->currency !== $holding->currency) {
            throw Refused::field($field, 'other_currency', ['currency' => $holding->currency]);
        }

        return $amount?->amount;
    }

    private function account(Holding $holding, ?string $id): void
    {
        // Looked at again only when it or who sees the holding is another: its owner may have hidden the account since, and that is theirs to do.
        if ($id !== null && ($id !== $holding->payout_account_id || $holding->isDirty('visibility'))) {
            $account = $this->accounts->one($id, 'payout_account_id', $holding->payout_account_id);
            $id = $account->id;
            if ($account->isPrivate() !== $holding->isPrivate()) {
                // Planned payouts are seen by whoever sees the account.
                throw Refused::field('payout_account_id', $holding->isPrivate() ? 'account_not_private' : 'account_not_shared');
            }
            if ($account->currency !== $holding->currency) {
                throw Refused::field('payout_account_id', 'other_currency', ['currency' => $holding->currency]);
            }
        }
        $holding->payout_account_id = $id;
    }

    private function ensureDaysFit(Holding $holding): void
    {
        $today = $this->rates->today();
        $problem = match (true) {
            $holding->isDirty('purchased_on') && $holding->purchased_on > $today => ['purchased_on', 'day_to_come'],
            ! $holding->exists && $holding->matures_on !== null && $holding->matures_on < $today => ['matures_on', 'day_has_passed'],
            $holding->matures_on !== null && $holding->purchased_on !== null && $holding->matures_on <= $holding->purchased_on => ['matures_on', 'ends_before_it_starts'],
            $holding->payout_frequency === Holding::AT_END && $holding->matures_on === null => ['matures_on', 'needed_to_pay_at_end'],
            $holding->isDirty('ended_on') && $holding->ended_on > $today => ['ended_on', 'day_to_come'],
            $holding->ended_on !== null && $holding->purchased_on !== null && $holding->ended_on < $holding->purchased_on => ['ended_on', 'ends_before_it_starts'],
            $holding->exists && $holding->isDirty('purchased_on') && $holding->purchased_on !== null && $holding->valuations()->where('valued_on', '<', $holding->purchased_on)->exists() => ['purchased_on', 'after_an_estimate'],
            default => null,
        };
        if ($problem !== null) {
            throw Refused::field(...$problem);
        }
    }
}
