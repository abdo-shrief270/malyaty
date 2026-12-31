<?php

namespace App\Modules\Ai\Support;

use App\Modules\Admin\Http\Resources\PlanRef;
use App\Modules\Admin\Http\Resources\UserRef;
use App\Modules\Admin\Support\PlanDirectory;
use App\Modules\Admin\Support\Platform;
use App\Modules\Ai\Models\AiJob;
use App\Modules\Entitlements\Models\UsageCounter;
use App\Modules\Entitlements\Models\WorkspaceSubscription;
use App\Modules\Entitlements\Support\WorkspaceEntitlements;
use App\Modules\Tenancy\Models\Workspace;

/**
 * What Claude cost in a month, for the panel: from `ai_jobs`, which knows what a call used and not what was said, and from
 * the counted `ai_credits`. The days are those of the platform's timezone.
 */
final class AiReport
{
    /** Why a call brought no answer, by what AiGateway noted. Anything else is `other`. */
    private const array REASONS = [
        AiGateway::TIMEOUT => 'timeout', '408' => 'timeout', '504' => 'timeout',
        'refusal' => 'declined',
        'max_tokens' => 'too_long', 'model_context_window_exceeded' => 'too_long', '413' => 'too_long',
        '429' => 'busy', '503' => 'busy', '529' => 'busy',
    ];

    private const string CREDITS = 'ai_credits';

    private const string COST = 'coalesce(sum(cost_micros), 0) as cost_micros, count(*) as calls';

    public function __construct(private readonly Platform $platform, private readonly PlanDirectory $plans, private readonly WorkspaceEntitlements $entitlements) {}

    /** @return array<string, mixed> */
    public function month(AiMonth $month): array
    {
        return [
            'month' => $month->key,
            'total' => $this->total($month),
            'days' => $this->days($month),
            'kinds' => array_values($month->jobs()->toBase()->selectRaw('kind, '.self::COST)->groupBy('kind')->orderByDesc('cost_micros')->orderBy('kind')->get()
                ->map(fn (object $row): array => ['kind' => (string) $row->kind, ...self::cost($row)])->all()),
            'failures' => $this->failures($month),
            'workspaces' => $this->dearestWorkspaces($month),
        ];
    }

    /** @return array{month: string, calls: int, cost_micros: int} */
    public function ofUser(string $userId): array
    {
        $month = AiMonth::current();

        return ['month' => $month->key, ...self::cost($month->jobs()->where('user_id', $userId)->toBase()->selectRaw(self::COST)->first())];
    }

    /** @return array<string, int> */
    private function total(AiMonth $month): array
    {
        $row = $month->jobs()->toBase()->selectRaw(self::COST.', count(distinct user_id) as people, count(*) filter (where status = ?) as failed,
            count(*) filter (where cost_micros is null) as unpriced_calls, count(*) filter (where kind = ? or status = ?) as uncounted', [AiJob::FAILED, 'onboarding', AiJob::FAILED])->first();
        $credits = $this->platform->across(fn (): int => (int) UsageCounter::query()->where('metric', self::CREDITS)->where('period', $month->key)->sum('value'));

        return [
            ...self::cost($row),
            // A chat message is one credit, however many calls it takes. An answer typed at sign-up is one call and no credit,
            // and a message without an answer ends in one failed call and gets its credit back.
            'messages' => $credits + (int) $row?->uncounted,
            'people' => (int) $row?->people,
            'failed' => (int) $row?->failed,
            'unpriced_calls' => (int) $row?->unpriced_calls,
        ];
    }

    /** @return list<array{date: string, cost_micros: int, calls: int}> */
    private function days(AiMonth $month): array
    {
        $rows = $month->jobs()->toBase()->selectRaw('(created_at at time zone ?)::date as day, '.self::COST, [AiMonth::timezone()])->groupBy('day')->get()->keyBy('day');

        return array_map(fn (string $day): array => ['date' => $day, ...self::cost($rows->get($day))], $month->days());
    }

    /** @return list<array{reason: string, count: int}> the most frequent first */
    private function failures(AiMonth $month): array
    {
        $counts = [];
        foreach ($month->jobs()->where('status', AiJob::FAILED)->toBase()->selectRaw('error, count(*) as calls')->groupBy('error')->get() as $row) {
            $reason = self::REASONS[(string) $row->error] ?? 'other';
            $counts[$reason] = ($counts[$reason] ?? 0) + (int) $row->calls;
        }
        ksort($counts);
        arsort($counts);

        return array_map(fn (string $reason, int $count): array => ['reason' => $reason, 'count' => $count], array_keys($counts), array_values($counts));
    }

    /** @return list<array<string, mixed>> */
    private function dearestWorkspaces(AiMonth $month): array
    {
        $rows = $month->jobs()->whereNotNull('workspace_id')->toBase()->selectRaw('workspace_id, '.self::COST)
            ->groupBy('workspace_id')->orderByDesc('cost_micros')->orderByDesc('calls')->orderBy('workspace_id')->limit(10)->get();
        $ids = $rows->pluck('workspace_id')->all();

        // Closed ones too, and owners who are suspended: the money is spent.
        $workspaces = Workspace::withTrashed()->with(['owner' => fn ($owner) => $owner->withTrashed()])->findMany($ids)->keyBy('id');
        [$planIds, $used] = $this->platform->across(fn (): array => [
            WorkspaceSubscription::query()->whereIn('workspace_id', $ids)->where('status', WorkspaceSubscription::ACTIVE)->pluck('plan_id', 'workspace_id'),
            UsageCounter::query()->whereIn('workspace_id', $ids)->where('metric', self::CREDITS)->where('period', $month->key)->pluck('value', 'workspace_id'),
        ]);

        $list = [];
        foreach ($rows as $row) {
            $workspace = $workspaces->get($row->workspace_id);
            $plan = $this->plans->find($planIds->get($row->workspace_id));
            // Removed for good since the first query, with its calls.
            if ($workspace?->owner === null) {
                continue;
            }
            $list[] = [
                'workspace' => ['id' => $workspace->id, 'name' => $workspace->name],
                'owner' => UserRef::of($workspace->owner),
                'plan' => $plan === null ? null : PlanRef::of($plan),
                ...self::cost($row),
                'used' => (int) $used->get($workspace->id),
                // Ten workspaces at most, so each says itself what it may use, with what was given on top of the plan.
                'limit' => $this->platform->within($workspace, null, fn (): ?int => $this->entitlements->limit(self::CREDITS)),
            ];
        }

        return $list;
    }

    /** @return array{cost_micros: int, calls: int} */
    private static function cost(?object $row): array
    {
        return ['cost_micros' => (int) ($row->cost_micros ?? 0), 'calls' => (int) ($row->calls ?? 0)];
    }
}
