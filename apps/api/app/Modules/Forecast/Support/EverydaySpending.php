<?php

namespace App\Modules\Forecast\Support;

use App\Modules\Accounts\Models\Account;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Reports\Support\ManyRows;
use App\Modules\Reports\Support\Period;
use App\Modules\Reports\Support\PostedLines;
use App\Modules\Reports\Support\ReportFilters;
use App\Modules\Reports\Support\Sums;
use App\Modules\Transactions\Models\Transaction;
use Carbon\CarbonImmutable;

/**
 * What the acting member spends on an average day besides what repeats, from the last three whole months. Also with credit cards, because that is paid from the
 * accounts later, and not from the other accounts that do not count.
 */
final class EverydaySpending
{
    private const int MONTHS = 3;

    public function __construct(private readonly PostedLines $lines, private readonly WorkspaceContext $context) {}

    /**
     * @return array{per_day: int, from: string, to: string}|null null for a role that may not see the transactions
     */
    public function of(Outlook $outlook): ?array
    {
        if (! $this->context->can('transactions.view')) {
            return null;
        }
        $month = CarbonImmutable::parse($outlook->today, 'UTC')->startOfMonth();
        $period = new Period($month->subMonths(self::MONTHS)->toDateString(), $month->subDay()->toDateString());
        $cards = Account::query()->visibleTo((string) $this->context->userId())->where('type', Account::CREDIT_CARD)->pluck('id')->all();
        $sum = Sums::read(ManyRows::read(fn () => $this->lines->in($period, new ReportFilters(type: Transaction::EXPENSE))
            ->whereIn('transactions.account_id', [...$outlook->accountIds, ...$cards])
            ->whereNull('transactions.scheduled_occurrence_id')
            ->toBase()->selectRaw('sum(transaction_lines.base_amount)::text as amount')->value('amount')));
        $days = (string) $month->subMonths(self::MONTHS)->diffInDays($month);

        return ['per_day' => Sum::of((int) bcround(bcdiv($sum, $days, 4), 0)), ...$period->toArray()];
    }
}
