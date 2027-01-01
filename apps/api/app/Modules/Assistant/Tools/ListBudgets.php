<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\MonthBudgets;
use App\Modules\Assistant\Support\ToolInput;

final class ListBudgets extends ReadTool
{
    public function name(): string
    {
        return 'list_budgets';
    }

    public function description(): string
    {
        return 'What the user plans to spend in a month, and how it stands: planned, spent, left or `over_by`, for categories and projects. `way` is how this workspace plans: `category_limit` for a limit for each category, `envelope` for income shared out over envelopes, `percentage` for needs, wants and savings as parts of the income, `none` for no plan yet. A category counts what is under it too.';
    }

    protected function module(): string
    {
        return 'budgets';
    }

    protected function permissions(): array
    {
        return ['budgets.view'];
    }

    protected function fields(): array
    {
        return ['month' => self::text('As YYYY-MM. This month when left out.')];
    }

    public function read(ToolInput $input, InnerApi $api): array
    {
        return MonthBudgets::of($api, $input->text('month'), withIds: true);
    }
}
