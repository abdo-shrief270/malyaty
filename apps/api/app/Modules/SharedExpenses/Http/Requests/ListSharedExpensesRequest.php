<?php

namespace App\Modules\SharedExpenses\Http\Requests;

use App\Modules\SharedExpenses\Models\SharedExpense;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class ListSharedExpensesRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $id = ['sometimes', 'nullable', 'bail', 'string', 'ulid'];
        $day = ['sometimes', 'nullable', 'bail', 'string', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2200-12-31'];

        return [
            'filter' => ['sometimes', 'nullable', 'array'],
            'filter.contact_id' => $id,
            'filter.transaction_id' => $id,
            'filter.group_label' => ['sometimes', 'nullable', 'bail', 'string', 'max:'.SharedExpense::MAX_GROUP],
            'filter.status' => ['sometimes', 'nullable', Rule::in(['open', 'settled'])],
            'filter.occurred_on' => ['sometimes', 'nullable', 'array:from,to'],
            'filter.occurred_on.from' => $day,
            'filter.occurred_on.to' => $day,
        ];
    }

    /**
     * What this member sees and asked for, the last day first.
     *
     * @return Builder<SharedExpense>
     */
    public function sharedExpenses(string $userId): Builder
    {
        $expenses = Transaction::query()->visibleTo($userId)->select(['id', 'occurred_on']);
        foreach (['from' => '>=', 'to' => '<='] as $end => $operator) {
            if (($day = $this->validated("filter.occurred_on.{$end}")) !== null) {
                $expenses->where('occurred_on', $operator, $day);
            }
        }
        $query = SharedExpense::query()->select(['shared_expenses.*', 'expenses.occurred_on'])
            ->joinSub($expenses->toBase(), 'expenses', fn (JoinClause $join) => $join->on('expenses.id', '=', 'shared_expenses.transaction_id'))
            ->orderByDesc('expenses.occurred_on');

        if (($contactId = $this->validated('filter.contact_id')) !== null) {
            $query->whereHas('shares', fn (Builder $shares) => $shares->where('contact_id', Str::lower($contactId)));
        }
        if (($transactionId = $this->validated('filter.transaction_id')) !== null) {
            $query->where('shared_expenses.transaction_id', Str::lower($transactionId));
        }
        if (($label = $this->validated('filter.group_label')) !== null) {
            $query->where('shared_expenses.group_label', $label);
        }
        if (($status = $this->validated('filter.status')) !== null) {
            $query->open($status === 'open');
        }

        return $query;
    }
}
