<?php

use App\Modules\Analytics\Actions\RecordUse;
use App\Modules\Analytics\Models\ProductEvent;
use App\Modules\Analytics\Support\Days;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Activity\ImpersonationContext;
use App\Modules\Tenancy\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../../Admin/Tests/Helpers.php';

/** Everything that is written, as `[name, user, workspace, module, day]`. */
function eventsWritten(?User $user = null): array
{
    return DB::table('product_events')->when($user !== null, fn ($query) => $query->where('user_id', $user->id))
        ->selectRaw("name, user_id, workspace_id, props->>'module' as module, ".Days::sql('occurred_at').' as day', [Days::timezone()])
        ->orderBy('name')->orderBy('day')->orderBy('module')->get()->map(fn (object $row) => array_values((array) $row))->all();
}

function usedApp(User $user, string ...$dates): User
{
    app(RecordUse::class)->handle($user->id, array_map(fn (string $date) => ['name' => ProductEvent::APP_USED, 'day' => CarbonImmutable::parse($date, Days::timezone())], $dates));

    return $user;
}

function usedModule(User $user, string $module, string $date, ?Workspace $workspace = null): void
{
    app(RecordUse::class)->handle($user->id, [['name' => ProductEvent::MODULE_USED, 'workspace_id' => $workspace?->id, 'module' => $module, 'day' => CarbonImmutable::parse($date, Days::timezone())]]);
}

/** What a super-admin does while they act as somebody, without the session around it. */
function asSupport(User $admin, Closure $work): mixed
{
    $context = app(ImpersonationContext::class);
    $context->begin($admin->id, (string) Str::ulid());
    try {
        return $work();
    } finally {
        $context->forget();
    }
}

/** Somebody who signed up at this moment in Cairo. */
function joinedAt(string $moment, array $attributes = []): User
{
    return User::factory()->create(['created_at' => CarbonImmutable::parse($moment, 'Africa/Cairo')->utc(), ...$attributes]);
}
