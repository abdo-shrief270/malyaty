<?php

namespace App\Modules\Contacts\Actions;

use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Support\DueBook;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use InvalidArgumentException;

/**
 * Adds to what is settled of a due, or takes something back. Called by Support\DuePayments, with the difference between the
 * posted payments and what was settled before. To pay a due use RecordDuePayment or LinkDuePayment.
 *
 * Two payments at once take turns on the due's row, so together they never settle more than is owed. The status follows,
 * and DueSettled is raised when nothing is left. It checks no permission and works for every kind.
 *
 * Refused, with codes the contract declares: `409 due_over_settled` when more would be settled
 * than is owed (`details.remaining`), `409 due_cancelled`, and `422 due_currency_mismatch` (`details.currency`).
 */
final class ChangeSettledAmount
{
    public function __construct(private readonly DueBook $dues) {}

    /**
     * @param  Money  $change  in the currency of the due: positive for a payment, negative for one that is taken back
     * @param  bool  $withoutActor  the activity log does not say who did it, see DuePayments
     */
    public function handle(Due $due, Money $change, bool $withoutActor = false): Due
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
        }, $withoutActor);
    }
}
