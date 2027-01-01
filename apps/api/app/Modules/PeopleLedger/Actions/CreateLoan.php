<?php

namespace App\Modules\PeopleLedger\Actions;

use App\Modules\Accounts\Support\EntryAccounts;
use App\Modules\Categories\Actions\EnsureSystemCategory;
use App\Modules\Categories\Models\Category;
use App\Modules\Categories\Support\CategoryTree;
use App\Modules\Categories\Support\EntryCategories;
use App\Modules\Contacts\Actions\CreateModuleDue;
use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Support\EntryContacts;
use App\Modules\Kernel\Money\Money;
use App\Modules\PeopleLedger\Support\Loans;
use App\Modules\PeopleLedger\Support\Refused;
use App\Modules\Transactions\Actions\CreateTransaction;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\TransactionBook;
use Illuminate\Support\Facades\DB;

/**
 * Records money that was lent or borrowed: the due and, with an account, the transaction that moved it. Both or neither.
 *
 * The due comes first, inside the same together(): the transaction names it, and nobody can pay or change a due that is not
 * there yet for them, so it needs no turn among the dues.
 */
final class CreateLoan
{
    public function __construct(
        private readonly EntryAccounts $accounts,
        private readonly EntryContacts $contacts,
        private readonly EntryCategories $categories,
        private readonly EnsureSystemCategory $systemCategory,
        private readonly CategoryTree $tree,
        private readonly CreateModuleDue $createDue,
        private readonly CreateTransaction $createTransaction,
        private readonly TransactionBook $book,
    ) {}

    /**
     * @param  array{direction: 'lent'|'borrowed', contact_id: string, amount: Money, account_id?: string|null, due_on?: string|null, title?: string|null, notes?: string|null, occurred_on?: string, category_id?: string|null, description?: string|null, tag_ids?: list<string>, fx_typed?: array{rate: string, per: string}|null}  $data
     */
    public function handle(array $data): Due
    {
        $isLent = $data['direction'] === 'lent';
        $title = $data['title'] ?? (string) __('people_ledger::loans.title_'.$data['direction'], locale: $this->tree->workspace()->locale);
        $due = fn (bool $isPrivate): Due => $this->createDue->handle(
            Due::LOAN, null, $data['contact_id'], Loans::DIRECTIONS[$data['direction']], $title, $data['amount'], $data['due_on'] ?? null,
            notes: $data['notes'] ?? null, withoutActor: $isPrivate,
        );
        $accountId = $data['account_id'] ?? null;
        if ($accountId === null) {
            return DB::transaction(function () use ($data, $due): Due {
                $this->contacts->one($data['contact_id']);

                return $due(false);
            });
        }

        // Before any lock, because it may have to be made.
        $categoryId = $data['category_id'] ?? $this->systemCategory->handle($isLent ? Loans::LENT : Loans::BORROWED)->id;

        return $this->book->together(function () use ($data, $due, $accountId, $isLent, $title, $categoryId): Due {
            $account = $this->accounts->one($accountId);
            $this->contacts->one($data['contact_id']);
            if (isset($data['category_id'])) {
                // Here and not only with the line it goes to, so an error names the field the client sent.
                $this->categories->one($categoryId, $isLent ? Category::EXPENSE : Category::INCOME);
            }
            $loan = $due($account->isPrivate());
            $transaction = $this->createTransaction->handle([
                'type' => $isLent ? Transaction::EXPENSE : Transaction::INCOME,
                'account_id' => $account->id,
                'amount' => $data['amount'],
                'contact_id' => $loan->contact_id,
                'description' => $data['description'] ?? $title,
                'lines' => [['category_id' => $categoryId]],
                'tag_ids' => $data['tag_ids'] ?? [],
                'source_ref' => Loans::reference($loan->id),
                ...(isset($data['occurred_on']) ? ['occurred_on' => $data['occurred_on']] : []),
                ...(isset($data['fx_typed']) ? ['fx_typed' => $data['fx_typed']] : []),
            ]);
            if (! $transaction->isPosted()) {
                // Nobody owes money that has not moved.
                throw Refused::because('loan_needs_approval');
            }

            return $loan;
        });
    }
}
