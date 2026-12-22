<?php

namespace App\Modules\Categories\Http\Requests;

use App\Modules\Categories\Models\Tag;
use Illuminate\Foundation\Http\FormRequest;

final class ListTagsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'filter' => ['sometimes', 'nullable', 'array'],
            'filter.name' => ['sometimes', 'nullable', 'string', 'max:50'],
        ];
    }

    /** The searched text as a LIKE pattern on `name_key`, its own wildcards taken literally. */
    public function pattern(): ?string
    {
        $name = $this->validated('filter.name');

        return is_string($name) ? '%'.addcslashes(Tag::keyOf($name), '\\%_').'%' : null;
    }
}
