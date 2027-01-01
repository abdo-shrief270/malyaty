<?php

namespace App\Modules\CreditCards\Actions;

use App\Modules\Accounts\Models\Account;
use App\Modules\CreditCards\Models\CreditCard;
use App\Modules\CreditCards\Support\CardBook;
use App\Modules\CreditCards\Support\Refused;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/** Sets what the bank agreed on, as a whole. The last statement day that has passed is closed right away, and the last one that is not paid follows. */
final class SaveCard
{
    public function __construct(private readonly WorkspaceContext $context, private readonly CardBook $book, private readonly ActivityLogger $activity) {}

    /**
     * @param  array{limit: Money, statement_day: int, due_day: int, min_payment_percent?: string, monthly_interest_rate?: string, annual_fee?: Money, annual_fee_month?: int|null, late_fee?: Money, cash_advance_fee_percent?: string, reward_type?: string, reward_rate?: string}  $data
     */
    public function handle(Account $account, array $data): void
    {
        DB::transaction(function () use ($account, $data): void {
            $account = $this->book->hold($account->id, (string) $this->context->userId()) ?? throw (new ModelNotFoundException)->setModel(Account::class, [$account->id]);
            if ($account->is_archived) {
                throw Refused::field('account_id', 'accounts::errors.account_is_archived');
            }
            Refused::unlessIn($account->currency, ['limit' => $data['limit'], 'annual_fee' => $data['annual_fee'] ?? null, 'late_fee' => $data['late_fee'] ?? null]);

            $nothing = Money::zero($account->currency);
            $card = CreditCard::query()->firstOrNew(['account_id' => $account->id]);
            $before = $card->getRawOriginal();
            $card->fill([
                'min_payment_percent' => '5', 'monthly_interest_rate' => '0', 'annual_fee' => $nothing, 'annual_fee_month' => null, 'late_fee' => $nothing,
                'cash_advance_fee_percent' => '0', 'reward_type' => CreditCard::NO_REWARD, 'reward_rate' => '0', ...$data,
            ])->save();
            $changes = [];
            foreach (array_diff_key($card->refresh()->getAttributes(), array_flip(['id', 'workspace_id', 'account_id', 'currency', 'created_at', 'updated_at'])) as $field => $new) {
                if (! array_key_exists($field, $before) || $before[$field] !== $new) {
                    $changes[$field] = ['old' => $before[$field] ?? null, 'new' => $new];
                }
            }
            if ($changes !== []) {
                // Of the account, so that it is for everybody or for the owner, as the card is.
                $this->activity->record('credit_card.updated', $account, $changes);
            }
            $this->book->close($card, $account);
            $this->book->remember($account);
            $this->book->correct($card, $account);
        });
    }
}
