<?php

namespace App\Modules\Projects\Http\Requests;

use App\Modules\Projects\Models\Project;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

final class ListProjectsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'filter' => ['sometimes', 'nullable', 'array'],
            'filter.status' => ['sometimes', 'nullable', 'bail', 'string', 'max:100', self::statuses(...)],
            'filter.contact_id' => ['sometimes', 'nullable', 'bail', 'string', 'ulid'],
            'filter.search' => ['sometimes', 'nullable', 'string', 'max:100'],
        ];
    }

    /**
     * @return Builder<Project>
     */
    public function projects(): Builder
    {
        $projects = Project::query();
        if (($status = $this->validated('filter.status')) !== null) {
            $projects->whereIn('status', explode(',', $status));
        }
        if (($contactId = $this->validated('filter.contact_id')) !== null) {
            $projects->where('contact_id', Str::lower($contactId));
        }
        if (($search = $this->validated('filter.search')) !== null) {
            $projects->search($search);
        }

        return $projects;
    }

    private static function statuses(string $attribute, mixed $value, Closure $fail): void
    {
        if (array_diff(explode(',', (string) $value), Project::STATUSES) !== []) {
            $fail('validation.in')->translate();
        }
    }
}
