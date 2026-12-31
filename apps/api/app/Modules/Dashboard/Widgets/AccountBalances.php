<?php

namespace App\Modules\Dashboard\Widgets;

use App\Modules\Accounts\Http\Resources\AccountResource;
use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Support\AccountTotals;
use App\Modules\Dashboard\Support\WidgetSource;
use App\Modules\Kernel\Http\Pagination\CursorPage;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Http\Request;

/** `account_balances`: what `GET /accounts` answers for the accounts in use. */
final class AccountBalances implements WidgetSource
{
    public function __construct(private readonly WorkspaceContext $context, private readonly AccountTotals $totals) {}

    public function data(): mixed
    {
        $accounts = Account::query()->visibleTo((string) $this->context->userId())->where('is_archived', false);

        return CursorPage::respond(
            (clone $accounts)->with('holder')->orderBy('sort'),
            new Request,
            AccountResource::class,
            ['totals' => $this->totals->of($accounts)],
        )->getData();
    }
}
