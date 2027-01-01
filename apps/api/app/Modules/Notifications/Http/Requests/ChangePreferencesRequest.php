<?php

namespace App\Modules\Notifications\Http\Requests;

use App\Modules\Notifications\Models\NotificationPreference;
use App\Modules\Notifications\Support\NotificationTypes;
use App\Modules\Notifications\Support\Preferences;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ChangePreferencesRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'groups' => ['sometimes', 'array', 'list', 'max:50'],
            // One that the member cannot be told about now is kept: a role or a module can come back.
            'groups.*.key' => ['required', 'bail', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                if (! app(NotificationTypes::class)->hasGroup((string) $value)) {
                    $fail('validation.in')->translate();
                }
            }],
            'groups.*.push' => ['sometimes', 'boolean:strict'],
            'groups.*.email' => ['sometimes', 'boolean:strict'],
            'days_before' => ['sometimes', 'integer:strict', Rule::in(Preferences::DAYS_BEFORE)],
            'digests' => ['sometimes', 'array'],
            'digests.weekly' => ['sometimes', 'boolean:strict'],
            'digests.monthly' => ['sometimes', 'boolean:strict'],
        ];
    }

    /**
     * @return array<string, array{push?: bool, email?: bool}>
     */
    public function channels(): array
    {
        $channels = [];
        foreach ($this->validated('groups', []) as $group) {
            $channels[$group['key']] = array_intersect_key($group, ['push' => true, 'email' => true]) + ($channels[$group['key']] ?? []);
        }
        foreach (['weekly' => NotificationPreference::WEEKLY, 'monthly' => NotificationPreference::MONTHLY] as $digest => $key) {
            if (($chosen = $this->validated("digests.{$digest}")) !== null) {
                $channels[$key] = ['email' => $chosen];
            }
        }

        return $channels;
    }

    public function daysBefore(): ?int
    {
        return $this->validated('days_before');
    }
}
