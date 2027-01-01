<?php

namespace App\Modules\Zakat\Actions;

use App\Modules\Accounts\Support\EntryAccounts;
use App\Modules\Categories\Actions\EnsureSystemCategory;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Transactions\Actions\CreateTransaction;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Zakat\Models\ZakatCalculation;
use App\Modules\Zakat\Support\MemberTurn;
use App\Modules\Zakat\Support\Refused;
use App\Modules\Zakat\ZakatServiceProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Records an expense that pays zakat, all that is left or a part, in the category "Zakat". It counts while that transaction is posted. It checks
 * no permission: ask for `zakat.create` and for that of recording transactions before.
 */
final class PayZakat
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly EnsureSystemCategory $categories,
        private readonly EntryAccounts $accounts,
        private readonly CreateTransaction $create,
        private readonly MemberTurn $turn,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @param  array{account_id: string, amount?: Money, occurred_on?: string}  $data  `amount` in the currency of the account; all that is left without it
     */
    public function handle(ZakatCalculation $calculation, array $data): ZakatCalculation
    {
        // Before the account is held, see EnsureSystemCategory.
        $category = $this->categories->handle(ZakatServiceProvider::CATEGORY);

        return DB::transaction(function () use ($calculation, $data, $category): ZakatCalculation {
            // Without a lock, which comes after the account and the transaction. Looked at again with it.
            $open = self::open($this->mine($calculation->id));
            if (! $open->isPositive()) {
                throw Refused::conflict('zakat_nothing_left');
            }
            $account = $this->accounts->one($data['account_id']);
            $amount = $data['amount'] ?? ($account->currency === $open->currency ? $open : throw Refused::fields(['amount' => 'amount_needed'], ['currency' => $account->currency]));
            if ($amount->currency !== $account->currency) {
                throw Refused::fields(['amount' => 'other_currency'], ['currency' => $account->currency]);
            }

            $id = Str::lower((string) Str::ulid());
            $transaction = $this->create->handle([
                'type' => Transaction::EXPENSE, 'account_id' => $account->id, 'amount' => $amount, 'lines' => [['category_id' => $category->id]], 'source_ref' => "zakat_payment:{$id}",
                ...isset($data['occurred_on']) ? ['occurred_on' => $data['occurred_on']] : [],
            ]);

            $this->turn->take();
            $calculation = $this->mine($calculation->id);
            $left = self::open($calculation);
            if (! $left->isPositive()) {
                throw Refused::conflict('zakat_nothing_left');
            }
            // In another currency nothing may come to exactly what is left, so the last unit may go over it.
            $last = $amount->currency === $left->currency ? 0 : intdiv($transaction->base_amount, max($amount->amount, 1)) + 1;
            if ($transaction->base_amount - $last > $left->amount) {
                throw Refused::fields(['amount' => 'more_than_left']);
            }
            $calculation->payments()->create(['id' => $id, 'transaction_id' => $transaction->id]);
            $this->activity->record('zakat.paid', $calculation, ['due_on' => $calculation->due_on, 'transaction_id' => $transaction->id, 'amount' => $amount->amount, 'currency' => $amount->currency]);

            return $calculation->unsetRelation('payments');
        });
    }

    private function mine(string $id): ZakatCalculation
    {
        return ZakatCalculation::query()->of($this->context->userId())->findOrFail($id);
    }

    /** What is not paid and not waiting to be. */
    private static function open(ZakatCalculation $calculation): Money
    {
        return $calculation->left()->minus($calculation->waiting());
    }
}
