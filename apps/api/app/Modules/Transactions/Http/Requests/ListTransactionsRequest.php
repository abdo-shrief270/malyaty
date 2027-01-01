<?php

namespace App\Modules\Transactions\Http\Requests;

use App\Modules\Categories\Models\Category;
use App\Modules\Categories\Models\Taggable;
use App\Modules\Currency\Rules\KnownCurrency;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Models\TransactionLine;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class ListTransactionsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $id = ['sometimes', 'nullable', 'bail', 'string', 'ulid'];
        $day = ['sometimes', 'nullable', 'bail', 'string', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2200-12-31'];
        $amount = ['sometimes', 'nullable', 'bail', 'string', 'regex:/\A\d{1,15}\z/'];

        return [
            'filter' => ['sometimes', 'nullable', 'array'],
            'filter.account_id' => $id,
            'filter.type' => ['sometimes', 'nullable', Rule::in(Transaction::TYPES)],
            'filter.direction' => ['sometimes', 'nullable', Rule::in([Transaction::IN, Transaction::OUT])],
            'filter.status' => ['sometimes', 'nullable', 'bail', 'string', 'max:100', self::statuses(...)],
            'filter.category_id' => $id,
            'filter.uncategorised' => ['sometimes', 'nullable', Rule::in(['true', 'false', '1', '0'])],
            'filter.tag_id' => $id,
            'filter.contact_id' => $id,
            'filter.project_id' => $id,
            'filter.cost_center_id' => $id,
            'filter.department_id' => $id,
            'filter.branch_id' => $id,
            'filter.source' => ['sometimes', 'nullable', Rule::in(Transaction::SOURCES)],
            'filter.visibility' => ['sometimes', 'nullable', Rule::in([Transaction::VISIBILITY_WORKSPACE, Transaction::VISIBILITY_PRIVATE])],
            'filter.occurred_on' => ['sometimes', 'nullable', 'array:from,to'],
            'filter.occurred_on.from' => $day,
            'filter.occurred_on.to' => $day,
            'filter.amount' => ['sometimes', 'nullable', 'array:currency,from,to'],
            // 1000 is ten pounds and one dinar.
            'filter.amount.currency' => ['nullable', 'required_with:filter.amount.from,filter.amount.to', 'bail', 'string', new KnownCurrency],
            'filter.amount.from' => $amount,
            'filter.amount.to' => $amount,
            'filter.search' => ['sometimes', 'nullable', 'string', 'max:100'],
        ];
    }

    /**
     * @param  Builder<Transaction>  $transactions  already read through `visibleTo`
     * @return Builder<Transaction>
     */
    public function filter(Builder $transactions): Builder
    {
        foreach (['account_id' => 'account_id', 'contact_id' => 'contact_id', 'branch_id' => 'branch_id', 'type' => 'type', 'direction' => 'direction', 'source' => 'source', 'visibility' => 'visibility', 'amount.currency' => 'currency'] as $field => $column) {
            if (($value = $this->validated("filter.{$field}")) !== null) {
                $transactions->where($column, Str::endsWith($column, '_id') ? Str::lower($value) : $value);
            }
        }

        $status = $this->validated('filter.status');
        $transactions->whereIn('status', $status !== null ? explode(',', $status) : array_diff(Transaction::STATUSES, [Transaction::VOID]));

        foreach (['occurred_on', 'amount'] as $column) {
            foreach (['from' => '>=', 'to' => '<='] as $end => $operator) {
                if (($value = $this->validated("filter.{$column}.{$end}")) !== null) {
                    $transactions->where($column, $operator, $value);
                }
            }
        }

        if (($categoryId = $this->validated('filter.category_id')) !== null) {
            $id = Str::lower($categoryId);
            $transactions->whereIn('id', TransactionLine::query()->select('transaction_id')->whereIn(
                'category_id',
                Category::query()->select('id')->where(fn (Builder $tree) => $tree->whereKey($id)->orWhere('parent_id', $id)),
            ));
        }
        if (($uncategorised = $this->validated('filter.uncategorised')) !== null) {
            $without = fn (Builder $any) => $any->where('type', '<>', Transaction::TRANSFER)
                ->whereExists(TransactionLine::query()->whereColumn('transaction_lines.transaction_id', 'transactions.id')->whereNull('category_id')->toBase());
            in_array($uncategorised, ['true', '1'], true) ? $transactions->where($without) : $transactions->whereNot($without);
        }
        if (($tagId = $this->validated('filter.tag_id')) !== null) {
            // Not taggedWith(), which joins the tags and is slow with many links: see PostedLines of Reports.
            $transactions->whereIn('id', Taggable::query()->select('taggable_id')->where('taggable_type', (new Transaction)->getMorphClass())->where('tag_id', Str::lower($tagId)));
        }
        foreach (TransactionLine::DIMENSIONS as $dimension) {
            if (($value = $this->validated("filter.{$dimension}")) !== null) {
                $transactions->whereIn('id', TransactionLine::query()->select('transaction_id')->where($dimension, Str::lower($value)));
            }
        }
        if (($search = $this->validated('filter.search')) !== null) {
            $transactions->search($search);
        }

        return $transactions;
    }

    private static function statuses(string $attribute, mixed $value, Closure $fail): void
    {
        if (array_diff(explode(',', (string) $value), Transaction::STATUSES) !== []) {
            $fail('validation.in')->translate();
        }
    }
}
