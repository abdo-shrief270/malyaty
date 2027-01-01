<?php

namespace App\Modules\Contacts\Actions;

use App\Modules\Accounts\Support\EntryAccounts;
use App\Modules\Categories\Support\EntryCategories;
use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Models\DuePayment;
use App\Modules\Contacts\Support\DuePayments;
use App\Modules\Contacts\Support\Invalid;
use App\Modules\Contacts\Support\PaymentCategories;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Transactions\Actions\CreateTransaction;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\Dimensions;
use App\Modules\Transactions\Support\TransactionBook;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Pays a due with a transaction that is recorded now: an income for a receivable, an expense for a payable, with the
 * contact of the due. For members and for the module that made the due (a bill is paid, a claim is reimbursed).
 *
 *     $payment = $this->record->handle($due, ['account_id' => $account->id]);              // all that is left, today
 *
 * It checks no permission. Look at `$payment->transaction->status`: a rule can hold it back, and then the due waits too. The
 * due you passed is stale afterwards.
 *
 * One due in one database transaction: it ends by locking the due, and nothing may lock an account after that. The row of
 * your own record comes after the due, in DueSettledAmountChanged: do not lock it before you call this (README.md).
 */
final class RecordDuePayment
{
    public function __construct(
        private readonly EntryAccounts $accounts,
        private readonly EntryCategories $categories,
        private readonly CreateTransaction $create,
        private readonly TransactionBook $book,
        private readonly DuePayments $payments,
        private readonly Dimensions $dimensions,
        private readonly PaymentCategories $defaults,
    ) {}

    /**
     * @param  array{account_id: string, amount?: Money, paid?: Money, occurred_on?: string, category_id?: string|null, description?: string|null, tag_ids?: list<string>, fx_typed?: array{rate: string, per: string}|null, status?: string}  $data  `amount` is in the currency of the due, all that is left without it; `paid` what moved in an account of another currency; without a category that of the kind of the due (PaymentCategories)
     */
    public function handle(Due $due, array $data): DuePayment
    {
        $default = isset($data['category_id']) ? null : $this->defaults->idFor($due);

        return DB::transaction(function () use ($due, $data, $default): DuePayment {
            // Without a lock: a due comes after accounts and transactions. confirm() looks again.
            $due = Due::query()->with('contact')->findOrFail($due->id);
            $amount = $this->payments->amountFor($due, $data['amount'] ?? null);
            if ($due->contact->is_archived) {
                throw ApiException::conflict('contact_is_archived', __('contacts::errors.due_of_archived_contact'));
            }

            $payment = $this->book->together(function () use ($due, $data, $amount, $default): DuePayment {
                $type = $due->direction === Due::RECEIVABLE ? Transaction::INCOME : Transaction::EXPENSE;
                $account = $this->accounts->one($data['account_id']);
                // Here and not only with the line it goes to, so an error names the field the client sent.
                $category = isset($data['category_id']) ? $this->categories->one($data['category_id'], $type) : null;
                $line = array_filter(['category_id' => $category->id ?? $default, 'project_id' => $this->project($due)]);
                $id = Str::lower((string) Str::ulid());

                $transaction = $this->create->handle([
                    'type' => $type,
                    'account_id' => $account->id,
                    'amount' => self::moved($amount, $data['paid'] ?? null, $account->currency),
                    'description' => array_key_exists('description', $data) ? $data['description'] : $due->title,
                    'contact_id' => $due->contact_id,
                    'tag_ids' => $data['tag_ids'] ?? [],
                    'status' => $data['status'] ?? Transaction::POSTED,
                    'source_ref' => self::reference($id),
                    ...(isset($data['occurred_on']) ? ['occurred_on' => $data['occurred_on']] : []),
                    ...(isset($data['fx_typed']) ? ['fx_typed' => $data['fx_typed']] : []),
                    ...($line === [] ? [] : ['lines' => [$line]]),
                ]);

                // Before together() ends: the transaction counts there, and so does what it pays.
                return $this->payments->add($due, $transaction, $amount, $id);
            });
            $this->payments->confirm($due, $payment, isRest: ! isset($data['amount']));

            return $payment;
        });
    }

    /** The `source_ref` of a transaction that was recorded for a payment. */
    public static function reference(string $paymentId): string
    {
        return "due_payment:{$paymentId}";
    }

    /** What the money is for goes with it. A project that is deleted, or whose module is off, must not keep anybody from paying. */
    private function project(Due $due): ?string
    {
        try {
            $this->dimensions->hold('project_id', array_filter(['project_id' => $due->project_id]), []);
        } catch (ApiException) {
            return null;
        }

        return $due->project_id;
    }

    /** What moves in the account. */
    private static function moved(Money $amount, ?Money $paid, string $currency): Money
    {
        if ($currency === $amount->currency) {
            return $paid === null || $paid->equals($amount) ? $amount : throw Invalid::field('paid', 'paid_is_amount');
        }

        return match (true) {
            $paid === null => throw Invalid::field('paid', 'paid_needed', ['currency' => $currency]),
            $paid->currency !== $currency => throw Invalid::field('paid', 'paid_of_other_currency', ['currency' => $currency]),
            ! $paid->isPositive() || $paid->amount > Transaction::MAX_AMOUNT => throw Invalid::field('paid', 'amount_out_of_range'),
            default => $paid,
        };
    }
}
