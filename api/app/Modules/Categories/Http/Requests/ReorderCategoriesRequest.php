<?php

namespace App\Modules\Categories\Http\Requests;

use App\Modules\Categories\Models\Category;
use Illuminate\Foundation\Http\FormRequest;

final class ReorderCategoriesRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        // Whether the list is the whole group and nothing else is decided by the Action, under its lock.
        return ['ids' => ['required', 'list', 'max:'.Category::MAX_PER_WORKSPACE]];
    }
}
