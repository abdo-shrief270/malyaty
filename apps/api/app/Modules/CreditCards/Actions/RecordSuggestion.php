<?php

namespace App\Modules\CreditCards\Actions;

use App\Modules\Accounts\Models\Account;
use App\Modules\Categories\Actions\EnsureSystemCategory;
use App\Modules\CreditCards\Support\CardBook;
use App\Modules\CreditCards\Support\Refused;
use App\Modules\CreditCards\Support\Suggestions;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Transactions\Actions\CreateTransaction;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\TransactionBook;

/** Records a fee or interest that was suggested, as an expense on the card. The transaction itself says that it is recorded. */
final class RecordSuggestion
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly ExchangeRates $rates,
        private readonly EnsureSystemCategory $category,
        private readonly TransactionBook $transactions,
        private readonly CreateTransaction $create,
        private readonly CardBook $book,
        private readonly Suggestions $suggestions,
    ) {}

    /**
     * @param  array{amount?: Money, occurred_on?: string}  $data  what the bank really took, when it is not what was suggested
     */
    public function handle(Account $account, string $kind, ?string $statementId, array $data = []): Transaction
    {
        return $this->transactions->together(function () use ($account, $kind, $statementId, $data): Transaction {
            // A category that is missing is made before anything is held.
            $categoryId = $this->category->handle(Suggestions::CATEGORIES[$kind])->id;
            $account = $this->book->hold($account->id, (string) $this->context->userId()) ?? throw Refused::suggestionGone();
            // Two at once: the second one waited, and finds the transaction of the first.
            $suggestion = array_find($this->suggestions->of($account), fn (array $one): bool => $one['kind'] === $kind && $one['statement_id'] === $statementId) ?? throw Refused::suggestionGone();
            Refused::unlessIn($account->currency, ['amount' => $data['amount'] ?? null]);

            return $this->create->handle([
                'type' => Transaction::EXPENSE,
                'account_id' => $account->id,
                'amount' => $data['amount'] ?? $suggestion['amount'],
                'occurred_on' => $data['occurred_on'] ?? $this->rates->today(),
                'lines' => [['category_id' => $categoryId]],
                'source' => Transaction::MANUAL,
                'source_ref' => $suggestion['ref'],
            ]);
        });
    }
}
