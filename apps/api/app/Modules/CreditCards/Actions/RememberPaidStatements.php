<?php

namespace App\Modules\CreditCards\Actions;

use App\Modules\CreditCards\Support\CardBook;
use Illuminate\Support\Facades\DB;

/** Money came onto a card or left it again: what its paid statements came to is remembered from now on. From a job, where nobody acts. */
final class RememberPaidStatements
{
    public function __construct(private readonly CardBook $book) {}

    public function handle(string $accountId): void
    {
        DB::transaction(function () use ($accountId): void {
            $account = $this->book->hold($accountId, null);
            if ($account !== null) {
                $this->book->remember($account);
            }
        });
    }
}
