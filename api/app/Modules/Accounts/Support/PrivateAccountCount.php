<?php

namespace App\Modules\Accounts\Support;

use App\Modules\Accounts\Models\Account;

/**
 * How many private accounts each member has, for the members screen and nothing else (docs/01-architecture.md §3): it is
 * the one thing others may learn about them. The only query that does not go through `visibleTo`; it reads no name, no
 * balance, no currency and no id, and nothing of these may be added.
 */
final class PrivateAccountCount
{
    /**
     * @return array<string, int> by user id, archived accounts included; a member without a private account is not in it
     */
    public function byMember(): array
    {
        return Account::query()->toBase()
            ->where('visibility', Account::VISIBILITY_PRIVATE)
            ->groupBy('owner_user_id')
            ->selectRaw('owner_user_id, count(*) as accounts')
            ->pluck('accounts', 'owner_user_id')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();
    }
}
