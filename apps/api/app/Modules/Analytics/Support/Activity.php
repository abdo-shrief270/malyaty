<?php

namespace App\Modules\Analytics\Support;

use App\Modules\Admin\Models\Impersonation;
use App\Modules\Admin\Support\Platform;
use App\Modules\Analytics\Models\ProductEvent;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Modules\ModuleRegistry;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** When one person, or a workspace, was here and what they used: days and moments, never what they recorded. */
final class Activity
{
    /** Somebody with one of these has a workspace to work in: their own, or one they joined. */
    public const array MEMBERSHIPS = [WorkspaceMember::ACTIVE, WorkspaceMember::SUSPENDED];

    /** A transaction with one of these counts, or did until it was cancelled. */
    public const array RECORDED = [Transaction::POSTED, Transaction::VOID];

    private const int DAYS = 30;

    public function __construct(private readonly Platform $platform, private readonly ModuleRegistry $modules) {}

    /** @return array<string, mixed> as `UserActivity` in the contract */
    public function ofUser(User $user): array
    {
        $today = Days::today();
        $used = $this->events(ProductEvent::APP_USED, ['user_id' => $user->id])->selectRaw(Days::sql('occurred_at').' as day', [Days::timezone()])->orderByDesc('occurred_at')->pluck('day')->all();
        // Support that acts as the user is on their devices screen too, but it was not them.
        $seenAt = $user->devices()->whereNotIn('id', Impersonation::query()->where('user_id', $user->id)->select('device_id'))->max('last_seen_at');
        $seenAt = $seenAt === null ? null : Carbon::parse($seenAt);
        $seenOn = array_filter([$used[0] ?? null, $seenAt === null ? null : Days::of($seenAt)]);

        $facts = (array) $this->platform->across(fn () => DB::query()
            ->selectSub(DB::table('workspace_members')->where('user_id', $user->id)->whereIn('status', self::MEMBERSHIPS)->selectRaw('min(coalesce(joined_at, created_at))'), 'workspace_ready')
            ->selectSub(DB::table('transactions')->where('created_by', $user->id)->whereIn('status', self::RECORDED)->selectRaw('min(created_at)'), 'first_transaction')
            ->selectSub(DB::table('invoices')->where('created_by', $user->id)->selectRaw('min(issued_at)'), 'first_invoice')
            ->first());
        // Only for who writes invoices: the others are not missing a step.
        $facts = array_filter($facts, fn (mixed $at, string $key): bool => $key !== 'first_invoice' || $at !== null, ARRAY_FILTER_USE_BOTH);
        $steps = ['signed_up' => $user->created_at, 'email_confirmed' => $user->email_verified_at, ...$facts];

        return [
            'last_seen_on' => $seenOn === [] ? null : max($seenOn),
            'last_seen_at' => $seenAt?->toIso8601ZuluString(),
            'days' => array_map(function (int $day) use ($today, $used): array {
                $date = $today->subDays(self::DAYS - 1 - $day)->toDateString();

                return ['date' => $date, 'used' => in_array($date, $used, true)];
            }, range(0, self::DAYS - 1)),
            'steps' => array_map(
                fn (string $key, mixed $at): array => ['key' => $key, 'at' => $at === null ? null : Carbon::parse($at)->toIso8601ZuluString()],
                array_keys($steps), $steps,
            ),
            'modules' => $this->modulesUsed(['user_id' => $user->id]),
        ];
    }

    /** @return array<string, mixed> as `WorkspaceActivity` in the contract */
    public function ofWorkspace(Workspace $workspace): array
    {
        $modules = $this->modulesUsed(['workspace_id' => $workspace->id]);

        return ['last_used_on' => $modules[0]['last_used_on'] ?? null, 'modules' => $modules];
    }

    /**
     * @param  array<string, string>  $of
     * @return list<array{key: string, last_used_on: string}> the last used first
     */
    private function modulesUsed(array $of): array
    {
        return array_values($this->events(ProductEvent::MODULE_USED, $of)
            ->selectRaw("props->>'module' as key, ".Days::sql('max(occurred_at)').' as day', [Days::timezone()])
            ->groupBy('key')->orderByDesc('day')->orderBy('key')->get()
            ->filter(fn (object $row): bool => isset($this->modules->features()[$row->key]))
            ->map(fn (object $row): array => ['key' => (string) $row->key, 'last_used_on' => (string) $row->day])->all());
    }

    /** @param  array<string, string>  $of */
    private function events(string $name, array $of): Builder
    {
        return ProductEvent::query()->toBase()->where('name', $name)->where($of);
    }
}
