<?php

namespace App\Modules\Accounts\Support;

use App\Modules\Accounts\Models\Account;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * The accounts a client chose for a row of another module. Call it inside the transaction that writes the row:
 *
 *     DB::transaction(function () use ($data) {
 *         $account = $this->accounts->one($data['account_id']);
 *         Transaction::query()->create(['account_id' => $account->id, 'currency' => $account->currency, ...]);
 *         $this->balances->move($account->id, $change);
 *     });
 *
 * An account is found when it is in the bound workspace and the acting member may see it. Without an acting member (a
 * job) that is the shared accounts only.
 *
 * Until that transaction ends the account can neither be deleted or archived nor change its currency or its visibility:
 * all of these take the row `for update`, which `for key share` keeps waiting. The other way around, this waits for
 * such a change that is under way and decides on what it left behind. A new name, a new opening balance and the
 * balances of others (AccountBalances) do not wait.
 */
final class EntryAccounts
{
    public function __construct(private readonly WorkspaceContext $context) {}

    /**
     * @param  string  $field  where a `422 validation_failed` points
     * @param  string|null  $current  the account the row has already: it may stay although it is archived
     */
    public function one(string $id, string $field = 'account_id', ?string $current = null): Account
    {
        return $this->many([$field => $id], $current === null ? [] : [$current])[$field];
    }

    /**
     * For a row with several accounts, or many rows, in one query. All fields that are wrong are named in one answer.
     *
     * @param  array<string, string>  $ids  account ids by the field they came in, such as `from_account_id`
     * @param  array<string>  $current  the accounts the row has already
     * @return array<string, Account> by the same fields
     */
    public function many(array $ids, array $current = []): array
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Accounts are held for a row only inside the transaction that writes it.');
        }

        $ids = array_map(Str::lower(...), $ids);
        $found = Account::query()->visibleTo((string) $this->context->userId())
            ->whereKey(array_values(array_unique(array_filter($ids, Str::isUlid(...)))))
            ->lock('for key share')->get()->keyBy('id');

        $accounts = $problems = [];
        foreach ($ids as $field => $id) {
            $account = $found->get($id);
            $problem = match (true) {
                // The same for "not there", "not in this workspace" and "somebody else's private one".
                $account === null => 'account_unknown',
                $account->is_archived && ! in_array($id, $current, true) => 'account_is_archived',
                default => null,
            };
            if ($problem !== null) {
                $problems[$field] = [__('accounts::errors.'.$problem)];
            } else {
                $accounts[$field] = $account;
            }
        }

        return $problems === [] ? $accounts : throw ApiException::unprocessable('validation_failed', details: ['fields' => $problems]);
    }
}
