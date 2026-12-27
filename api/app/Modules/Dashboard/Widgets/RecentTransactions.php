<?php

namespace App\Modules\Dashboard\Widgets;

use App\Modules\Dashboard\Support\WidgetSource;
use App\Modules\Kernel\Http\Pagination\CursorPage;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Transactions\Http\Resources\TransactionResource;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\TransactionTotals;
use Illuminate\Http\Request;

/** `recent_transactions`: what `GET /transactions` answers for a page of five. */
final class RecentTransactions implements WidgetSource
{
    private const int SHOWN = 5;

    public function __construct(private readonly WorkspaceContext $context, private readonly TransactionTotals $totals) {}

    public function data(): mixed
    {
        $transactions = Transaction::query()->visibleTo((string) $this->context->userId())->where('status', '<>', Transaction::VOID);

        return CursorPage::respond(
            TransactionResource::load(clone $transactions)->orderByDesc('occurred_on'),
            new Request(['limit' => (string) self::SHOWN]),
            TransactionResource::class,
            ['totals' => $this->totals->of($transactions)],
        )->getData();
    }
}
