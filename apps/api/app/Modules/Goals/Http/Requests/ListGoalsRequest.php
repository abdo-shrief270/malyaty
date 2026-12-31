<?php

namespace App\Modules\Goals\Http\Requests;

use App\Modules\Goals\Models\Goal;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;

final class ListGoalsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'filter' => ['sometimes', 'nullable', 'array'],
            'filter.status' => ['sometimes', 'nullable', 'bail', 'string', 'max:100', self::statuses(...)],
        ];
    }

    /**
     * @return Builder<Goal>
     */
    public function goals(): Builder
    {
        $status = $this->validated('filter.status');

        return Goal::query()->when($status !== null, fn (Builder $goals) => $goals->whereIn('status', explode(',', (string) $status)));
    }

    private static function statuses(string $attribute, mixed $value, Closure $fail): void
    {
        if (array_diff(explode(',', (string) $value), Goal::STATUSES) !== []) {
            $fail('validation.in')->translate();
        }
    }
}
