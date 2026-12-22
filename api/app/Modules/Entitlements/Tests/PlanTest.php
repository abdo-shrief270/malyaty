<?php

use App\Modules\Entitlements\Actions\SubscribeWorkspace;
use App\Modules\Entitlements\Models\Plan;
use App\Modules\Entitlements\Models\WorkspaceSubscription;
use App\Modules\Entitlements\Support\WorkspaceEntitlements;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

it('ships one default plan with every module and the launch limits', function () {
    $plan = Plan::default();

    expect(Plan::query()->count())->toBe(1)
        ->and($plan->key)->toBe('free')
        ->and($plan->includes('anything'))->toBeTrue()
        ->and($plan->limit('ai_credits'))->toBe(100)
        ->and($plan->limit('members'))->toBe(10)
        ->and($plan->limit('not_a_metric'))->toBeNull();
});

it('puts every new workspace on the default plan', function () {
    $workspace = Tenants::workspace();

    Tenants::within($workspace, function () {
        $subscription = WorkspaceSubscription::query()->sole();

        expect($subscription->status)->toBe('active')
            ->and($subscription->plan->key)->toBe('free')
            ->and($subscription->started_at)->not->toBeNull()
            ->and(app(WorkspaceEntitlements::class)->plan()->key)->toBe('free')
            ->and(ActivityLog::query()->where('action', 'subscription.started')->sole()->changes)->toEqual(['plan' => 'free']);
    });
});

it('moves a workspace to another plan and keeps the old one as history', function () {
    $workspace = Tenants::workspace();
    $other = Tenants::workspace();

    $plan = Features::plan($workspace, ['fx_ledger'], ['ai_credits' => 5]);

    Tenants::within($workspace, function () use ($plan) {
        expect(WorkspaceSubscription::query()->orderBy('id')->pluck('status')->all())->toBe(['ended', 'active'])
            ->and(WorkspaceSubscription::query()->where('status', 'ended')->sole()->ends_at)->not->toBeNull()
            ->and(app(WorkspaceEntitlements::class)->plan()->is($plan))->toBeTrue();

        // Subscribing to the plan it is already on changes nothing.
        app(SubscribeWorkspace::class)->handle($plan);
        expect(WorkspaceSubscription::query()->count())->toBe(2);
    });
    Tenants::within($other, fn () => expect(app(WorkspaceEntitlements::class)->plan()->key)->toBe('free'));
});

it('allows only one active subscription per workspace', function () {
    $workspace = Tenants::workspace();

    $second = fn () => Tenants::within($workspace, fn () => DB::transaction(
        fn () => WorkspaceSubscription::query()->create(['plan_id' => Plan::default()->id, 'status' => 'active', 'started_at' => now()]),
    ));

    expect($second)->toThrow(UniqueConstraintViolationException::class);
});

it('locks the workspace before it looks at the plan, so two changes at once take turns', function () {
    $workspace = Tenants::workspace();
    $plan = Plan::query()->create(['key' => 'pro', 'name' => 'Pro', 'modules' => ['*'], 'limits' => []]);
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    Tenants::within($workspace, fn () => app(SubscribeWorkspace::class)->handle($plan));

    $subscriptions = array_keys(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'workspace_subscriptions')));
    $lock = array_key_first(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from "workspaces"') && str_ends_with($sql, 'for update')));
    expect($lock)->not->toBeNull()->toBeLessThan($subscriptions[0]);
});
