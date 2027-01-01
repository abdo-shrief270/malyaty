<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\ToolInput;

final class MoneyReport extends ReadTool
{
    private const array REPORTS = ['by_category' => 'by-category', 'over_time' => 'trend', 'cash_flow' => 'cash-flow'];

    public function name(): string
    {
        return 'money_report';
    }

    public function description(): string
    {
        return 'Sums of a period in the base currency. "by_category": spending or income by category, with the total of the period before. "over_time": income and spending for each week or month. "cash_flow": what came in and went out, with the balances. Money lent, borrowed or paid back, and what was paid for others, is only in "cash_flow", as `loans_in` and `loans_out`. Use it for every question about how much, never add up transactions yourself.';
    }

    protected function permissions(): array
    {
        return ['reports.view'];
    }

    protected function fields(): array
    {
        return [
            'report' => self::choice(array_keys(self::REPORTS)),
            'from' => self::day('The first day.'),
            'to' => self::day('The last day.'),
            'type' => self::choice(['expense', 'income'], 'For by_category and over_time.'),
            'interval' => self::choice(['week', 'month'], 'For over_time and cash_flow.'),
            'account_id' => self::text('Only this account.'),
            'category_id' => self::text('Only this category and those under it. Not for cash_flow.'),
            'contact_id' => self::text('Only this contact. Not for cash_flow.'),
        ];
    }

    protected function required(): array
    {
        return ['report', 'from', 'to'];
    }

    public function read(ToolInput $input, InnerApi $api): array
    {
        $report = $input->text('report') ?? '';
        $query = $input->only('from', 'to', ...($report === 'by_category' ? ['type'] : ['interval']));
        $query['filter'] = $input->only('account_id', 'category_id', 'contact_id', ...($report === 'over_time' ? ['type'] : []));

        return $api->get('reports/'.(self::REPORTS[$report] ?? self::REPORTS['by_category']), array_filter($query))['data'];
    }
}
