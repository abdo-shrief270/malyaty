<?php

namespace App\Modules\Analytics\Http\Requests;

use App\Modules\Admin\Support\Platform;
use App\Modules\Analytics\Models\ProductEvent;
use App\Modules\Analytics\Support\Days;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Modules\ModuleRegistry;
use App\Modules\Tenancy\Models\WorkspaceMember;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreEventsRequest extends FormRequest
{
    /** A screen of a module was opened. */
    private const string SCREEN_OPENED = 'screen.opened';

    /** A phone sends later what happened without a network, and its clock can be wrong. */
    private const int LATE_HOURS = 48;

    /**
     * @return array<string, mixed>
     */
    public function rules(ModuleRegistry $modules, Platform $platform): array
    {
        /** @var User $user */
        $user = $this->user();
        $workspaces = $platform->across(fn () => WorkspaceMember::query()
            ->where('user_id', $user->id)
            ->where('status', WorkspaceMember::ACTIVE)
            ->whereHas('workspace')
            ->pluck('workspace_id')->all());

        return [
            'events' => ['required', 'list', 'max:50'],
            'events.*' => ['array'],
            'events.*.name' => ['required', 'string', Rule::in([self::SCREEN_OPENED])],
            'events.*.module' => ['required', 'string', Rule::in(array_keys($modules->features()))],
            'events.*.workspace_id' => ['nullable', 'string', Rule::in($workspaces)],
            'events.*.occurred_at' => ['nullable', 'string', 'date'],
        ];
    }

    /**
     * @return list<array{name: string, workspace_id: string|null, module: string, day: CarbonImmutable}>
     */
    public function uses(): array
    {
        return array_values(array_map(fn (array $event): array => [
            'name' => ProductEvent::MODULE_USED,
            'workspace_id' => $event['workspace_id'] ?? null,
            'module' => $event['module'],
            'day' => self::day($event['occurred_at'] ?? null),
        ], $this->validated('events')));
    }

    private static function day(?string $moment): CarbonImmutable
    {
        $now = CarbonImmutable::now(Days::timezone());
        $at = $moment === null ? $now : CarbonImmutable::parse($moment, 'UTC')->setTimezone($now->getTimezone());

        return ($at->between($now->subHours(self::LATE_HOURS), $now) ? $at : $now)->startOfDay();
    }
}
