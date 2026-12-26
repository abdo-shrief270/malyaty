<?php

namespace App\Modules\Transactions\Http\Requests;

use App\Modules\Transactions\Models\TransactionTemplate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ListTemplatesRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $flag = ['sometimes', 'nullable', Rule::in(['true', 'false', '1', '0'])];

        return ['filter' => ['sometimes', 'nullable', 'array'], 'filter.is_favorite' => $flag, 'filter.is_shared' => $flag];
    }

    /**
     * @param  Builder<TransactionTemplate>  $templates
     * @return Builder<TransactionTemplate>
     */
    public function filter(Builder $templates): Builder
    {
        if (($favorite = $this->flag('is_favorite')) !== null) {
            $templates->where('is_favorite', $favorite);
        }
        if (($shared = $this->flag('is_shared')) !== null) {
            $templates->whereNull('user_id', not: ! $shared);
        }

        return $templates;
    }

    private function flag(string $field): ?bool
    {
        $value = $this->validated("filter.{$field}");

        return $value === null ? null : in_array($value, ['true', '1'], true);
    }
}
