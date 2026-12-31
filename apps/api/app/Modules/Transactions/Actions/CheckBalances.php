<?php

namespace App\Modules\Transactions\Actions;

use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Support\AccountBalances;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Money\Money;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\BalanceDrift;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Compares the balances of the bound workspace with what is recorded: opening balance plus posted transactions
 * (docs/01-architecture.md §5). Private accounts too, so the result is for the log and nobody's screen.
 *
 * While others write: a transaction and the balance it moves become visible in one commit, and the comparison is one
 * statement, which sees all of a commit or nothing of it.
 */
final class CheckBalances
{
    public function __construct(private readonly AccountBalances $balances, private readonly ActivityLogger $activity) {}

    /**
     * @param  bool  $repair  move the balances to where they belong
     * @return list<BalanceDrift> the accounts that are off, or were
     */
    public function handle(bool $repair = false): array
    {
        $drifts = [];
        foreach ($this->drifting()->orderBy('accounts.id')->get() as $account) {
            $drift = self::driftOf($account);
            $drift = $repair ? $this->repair($drift) : $drift;
            if ($drift !== null) {
                $drifts[] = $drift;
            }
        }

        return $drifts;
    }

    /** Null when it is right by now. */
    private function repair(BalanceDrift $drift): ?BalanceDrift
    {
        return DB::transaction(function () use ($drift): ?BalanceDrift {
            // Whoever was moving it has ended, and nobody moves it until this does. So what the next statement sees is all
            // there is, and what others have written and not committed moves the balance after this.
            Account::query()->whereKey($drift->accountId)->lock('for no key update')->first(['id']);
            $account = $this->drifting()->whereKey($drift->accountId)->first();
            if ($account === null) {
                return null;
            }

            $now = self::driftOf($account);
            $moved = $this->balances->move($now->accountId, Money::of((int) $now->difference, $now->currency));
            $this->activity->record('account.balance_repaired', $moved, ['difference' => (int) $now->difference, 'currency' => $now->currency]);

            return new BalanceDrift($now->accountId, $now->currency, $now->difference, isRepaired: true);
        });
    }

    /**
     * @return Builder<Account>
     */
    private function drifting(): Builder
    {
        $posted = Transaction::query()->posted()->groupBy('account_id')
            ->selectRaw("account_id, sum(case direction when 'in' then amount else -amount end) as moved");
        $difference = 'accounts.opening_balance_amount + coalesce(posted.moved, 0) - accounts.current_balance_amount';

        return Account::query()->leftJoinSub($posted, 'posted', 'posted.account_id', '=', 'accounts.id')
            ->whereRaw("{$difference} <> 0")
            ->select(['accounts.id', 'accounts.currency'])
            ->selectRaw("({$difference})::text as difference");
    }

    private static function driftOf(Account $account): BalanceDrift
    {
        /** @var numeric-string $difference a bigint sum as text, from drifting() */
        $difference = $account->getAttribute('difference');

        return new BalanceDrift($account->id, $account->currency, $difference);
    }
}
