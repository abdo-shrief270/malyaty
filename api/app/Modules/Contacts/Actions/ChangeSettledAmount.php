<?php

namespace App\Modules\Contacts\Actions;

use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Support\DueBook;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use InvalidArgumentException;

/**
 * Adds a payment to what is settled of a due, or takes one back, for the module that writes `due_payments` (WP-108):
 *
 *     DB::transaction(function () use ($due, $transaction, $amount) {
 *         DuePayment::query()->create(['due_id' => $due->id, 'transaction_id' => $transaction->id, 'amount' => $amount]);
 *         $this->changeSettledAmount->handle($due, $amount);                 // or $amount->negated()
 *     });
 *
 * Two payments at once take turns on the due's row, so together they never settle more than is owed. The status follows,
 * and DueSettled is raised when nothing is left. It checks no permission and works for every kind.
 *
 * Refused, with codes the calling endpoint declares in its contract: `409 due_over_settled` when more would be settled
 * than is owed (`details.remaining`), `409 due_cancelled`, and `422 due_currency_mismatch` (`details.currency`).
 */
final class ChangeSettledAmount
{
    public function __construct(private readonly DueBook $dues) {}

    /**
     * @param  Money  $change  in the currency of the due: positive for a payment, negative for one that is taken back
     */
    public function handle(Due $due, Money $change): Due
    {
        if ($change->isZero()) {
            throw new InvalidArgumentException('A payment of nothing changes nothing.');
        }

        return $this->dues->change($due->id, function (Due $due) use ($change): void {
            if ($due->status === Due::CANCELLED) {
                throw ApiException::conflict('due_cancelled', __('contacts::errors.due_cancelled'));
            }
            if ($change->currency !== $due->currency) {
                throw ApiException::unprocessable('due_currency_mismatch', __('contacts::errors.due_currency_mismatch', ['currency' => $due->currency]), ['currency' => $due->currency]);
            }
            $remaining = $due->amount->minus($due->settled);
            if ($change->compare($remaining) > 0) {
                throw ApiException::conflict('due_over_settled', __('contacts::errors.due_over_settled'), ['remaining' => $remaining->toArray()]);
            }
            if ($change->compare($due->settled->negated()) < 0) {
                throw new InvalidArgumentException('More is taken back than was ever settled.');
            }

            $due->settled = $due->settled->plus($change);
        });
    }
}
