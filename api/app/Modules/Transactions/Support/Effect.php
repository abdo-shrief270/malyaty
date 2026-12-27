<?php

namespace App\Modules\Transactions\Support;

use App\Modules\Kernel\Money\Money;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Models\TransactionLine;

/**
 * What a posted transaction counts for: in the balance of its account and in every total and report. Null stands for one
 * that does not count.
 */
final readonly class Effect
{
    /**
     * @param  Money  $change  what it does to the balance: negative when the money goes out
     * @param  int  $baseAmount  minor units of the base currency, above zero in both directions
     * @param  string  $occurredOn  Y-m-d
     * @param  list<array{category_id: string|null, amount: int, base_amount: int, project_id: string|null, department_id: string|null, cost_center_id: string|null}>  $lines
     */
    public function __construct(
        public string $accountId,
        public string $type,
        public Money $change,
        public int $baseAmount,
        public string $occurredOn,
        public ?string $contactId,
        public ?string $branchId,
        public array $lines,
    ) {}

    public static function of(Transaction $transaction): ?self
    {
        if (! $transaction->isPosted()) {
            return null;
        }

        return new self(
            $transaction->account_id,
            $transaction->type,
            $transaction->signedAmount(),
            $transaction->base_amount,
            $transaction->occurred_on,
            $transaction->contact_id,
            $transaction->branch_id,
            array_values($transaction->lines->map(fn (TransactionLine $line): array => [
                'category_id' => $line->category_id,
                'amount' => $line->amount,
                'base_amount' => $line->base_amount,
                'project_id' => $line->project_id,
                'department_id' => $line->department_id,
                'cost_center_id' => $line->cost_center_id,
            ])->all()),
        );
    }

    /** Whether two of them count for the same, in whatever order their lines are. */
    public static function same(?self $one, ?self $other): bool
    {
        return self::key($one) === self::key($other);
    }

    private static function key(?self $effect): string
    {
        if ($effect === null) {
            return '';
        }
        $lines = array_map(serialize(...), $effect->lines);
        sort($lines);

        return serialize([$effect->accountId, $effect->type, $effect->change, $effect->baseAmount, $effect->occurredOn, $effect->contactId, $effect->branchId, $lines]);
    }
}
