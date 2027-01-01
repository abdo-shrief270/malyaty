<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Admin\Models\AdminAuditLog;
use App\Modules\Admin\Support\Platform;
use App\Modules\Ai\Models\AiJob;
use App\Modules\Ai\Models\AiSettings;
use App\Modules\Ai\Testing\FakeClaude;
use App\Modules\Auth\Models\User;
use App\Modules\Entitlements\Models\Plan;
use App\Modules\Entitlements\Models\UsageCounter;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../../Admin/Tests/Helpers.php';

beforeEach(function () {
    // Midnight has passed in Cairo and not in UTC.
    $this->travelTo('2026-12-03 22:30:00');
    config(['services.anthropic.key' => 'test-key']);
    $this->omar = User::factory()->create(['name' => 'Omar']);
    $this->studio = Tenants::workspace($this->omar, ['name' => 'Omar freelance']);
    $this->job = fn (array $with = []) => AiJob::query()->create(['user_id' => $this->omar->id, 'workspace_id' => $this->studio->id, 'kind' => 'assistant', 'status' => 'done',
        'model' => 'claude-opus-5-6', 'cost_micros' => 1000, 'created_at' => now(), ...$with]);
    $this->credits = fn (Workspace $workspace, int $used, string $period = '2026-12') => Tenants::within($workspace,
        fn () => UsageCounter::query()->create(['metric' => 'ai_credits', 'period' => $period, 'value' => $used]));
    $this->admin = asSuperAdmin();
});

it('shows what the month cost', function () {
    $sara = User::factory()->create();
    ($this->job)();
    ($this->job)(['cost_micros' => 2000, 'created_at' => '2026-12-02 21:59:59']);
    ($this->job)(['cost_micros' => null, 'model' => 'claude-new', 'created_at' => '2026-12-02 22:00:00']);
    ($this->job)(['user_id' => $sara->id, 'workspace_id' => null, 'kind' => 'onboarding', 'cost_micros' => 500]);
    // November in Cairo, though December in nobody's UTC.
    ($this->job)(['cost_micros' => 7777, 'created_at' => '2026-11-30 21:59:59']);
    foreach (['timeout', '504', 'refusal', 'max_tokens', '413', '529', '401', 'APIConnectionException'] as $error) {
        ($this->job)(['status' => 'failed', 'error' => $error, 'cost_micros' => 0, 'created_at' => '2026-12-01 10:00:00']);
    }
    ($this->credits)($this->studio, 2);
    ($this->credits)($this->studio, 90, '2026-11');

    $data = panel()->getJson('/api/v1/admin/ai')->assertOk()->assertContract()->json('data');

    expect($data)->toMatchArray([
        'settings' => ['is_enabled' => true, 'monthly_limit_micros' => null, 'is_paused' => false, 'paused_because' => null, 'counted_micros' => null],
        'is_configured' => true, 'month' => '2026-12',
        // 2 answered in the chat, 1 at sign-up, 8 without an answer.
        'total' => ['cost_micros' => 3500, 'calls' => 12, 'messages' => 11, 'people' => 2, 'failed' => 8, 'unpriced_calls' => 1],
        'days' => [
            ['date' => '2026-12-01', 'cost_micros' => 0, 'calls' => 8],
            ['date' => '2026-12-02', 'cost_micros' => 2000, 'calls' => 1],
            ['date' => '2026-12-03', 'cost_micros' => 0, 'calls' => 1],
            ['date' => '2026-12-04', 'cost_micros' => 1500, 'calls' => 2],
        ],
        'kinds' => [['kind' => 'assistant', 'cost_micros' => 3000, 'calls' => 11], ['kind' => 'onboarding', 'cost_micros' => 500, 'calls' => 1]],
        'failures' => [['reason' => 'other', 'count' => 2], ['reason' => 'timeout', 'count' => 2], ['reason' => 'too_long', 'count' => 2],
            ['reason' => 'busy', 'count' => 1], ['reason' => 'declined', 'count' => 1]],
    ]);

    $november = panel()->getJson('/api/v1/admin/ai?month=2026-11')->assertOk()->assertContract()->json('data');
    expect($november['total'])->toMatchArray(['cost_micros' => 7777, 'calls' => 1, 'messages' => 90])
        ->and($november['days'])->toHaveCount(30)->and($november['days'][29])->toBe(['date' => '2026-11-30', 'cost_micros' => 7777, 'calls' => 1])
        ->and($november['workspaces'][0]['used'])->toBe(90);
});

it('shows what looks at a month cost, each as one message', function () {
    foreach ([[], ['status' => 'failed', 'error' => '529', 'cost_micros' => 0]] as $with) {
        ($this->job)(['kind' => 'insight', 'cost_micros' => 3000, ...$with]);
    }
    ($this->job)();
    ($this->credits)($this->studio, 2);

    $data = panel()->getJson('/api/v1/admin/ai')->assertOk()->assertContract()->json('data');
    expect($data['kinds'])->toBe([['kind' => 'insight', 'cost_micros' => 3000, 'calls' => 2], ['kind' => 'assistant', 'cost_micros' => 1000, 'calls' => 1]])
        ->and($data['total'])->toMatchArray(['messages' => 3, 'failed' => 1]);
});

it('counts an exchange with Claude as the messages it was', function () {
    $claude = FakeClaude::install($this->omar);
    $send = fn () => Tenants::as($this, $this->omar, $this->studio)->postJson('/api/v1/assistant/conversations', ['text' => 'Hi'])->assertCreated();
    // Two calls for one answer, then a message that Claude declines.
    $claude->calls('list_features')->says('There.')->says('', 'refusal');
    adminNewVisitor();
    $send();
    $send();
    $this->flushHeaders();
    signInToWeb($this->admin);

    expect(panel()->getJson('/api/v1/admin/ai')->assertOk()->json('data.total'))->toMatchArray(['calls' => 3, 'messages' => 2, 'failed' => 1, 'people' => 1]);
});

it('says what the limit counts when the price of a call is not known', function () {
    ($this->job)();
    ($this->job)(['cost_micros' => null, 'model' => 'claude-new', 'input_tokens' => 1000, 'output_tokens' => 100]);
    // At $4 and $20 for a million, the dearest in the list.
    $data = panel()->getJson('/api/v1/admin/ai')->assertOk()->assertContract()->json('data');
    expect($data['total'])->toMatchArray(['cost_micros' => 1000, 'unpriced_calls' => 1])->and($data['settings']['counted_micros'])->toBe(7000);

    // It is about now, whichever month is shown.
    expect(panel()->getJson('/api/v1/admin/ai?month=2026-11')->assertOk()->assertContract()->json('data.settings.counted_micros'))->toBe(7000)
        ->and(panel()->patchJson('/api/v1/admin/ai/settings', ['is_enabled' => true])->assertOk()->assertContract()->json('data.counted_micros'))->toBe(7000);
});

it('still counts what people and workspaces used that are gone for good', function () {
    ($this->job)();
    ($this->job)(['user_id' => null, 'workspace_id' => null, 'cost_micros' => 5000]);
    ($this->job)(['user_id' => null, 'workspace_id' => null, 'cost_micros' => 0, 'status' => 'failed', 'error' => '529']);

    $data = panel()->getJson('/api/v1/admin/ai')->assertOk()->assertContract()->json('data');
    expect($data['total'])->toMatchArray(['cost_micros' => 6000, 'calls' => 3, 'people' => 1, 'failed' => 1])
        ->and($data['days'][3])->toBe(['date' => '2026-12-04', 'cost_micros' => 6000, 'calls' => 3])
        ->and($data['kinds'])->toBe([['kind' => 'assistant', 'cost_micros' => 6000, 'calls' => 3]])
        ->and($data['failures'])->toBe([['reason' => 'busy', 'count' => 1]])
        ->and(array_column($data['workspaces'], 'cost_micros'))->toBe([1000]);
});

it('lists the ten dearest workspaces with their owner, plan and credits', function () {
    foreach (range(1, 11) as $i) {
        ($this->job)(['workspace_id' => Tenants::workspace(null, ['name' => "W{$i}"])->id, 'cost_micros' => $i * 10]);
    }
    ($this->job)();
    ($this->job)();
    ($this->credits)($this->studio, 7);
    Tenants::within($this->studio, fn () => $this->studio->delete());
    $this->omar->delete();

    $list = panel()->getJson('/api/v1/admin/ai')->assertOk()->assertContract()->json('data.workspaces');

    $plan = Plan::default();
    expect(array_column(array_column($list, 'workspace'), 'name'))->toBe(['Omar freelance', 'W11', 'W10', 'W9', 'W8', 'W7', 'W6', 'W5', 'W4', 'W3'])
        ->and($list[0])->toBe([
            'workspace' => ['id' => $this->studio->id, 'name' => 'Omar freelance'], 'owner' => ['id' => $this->omar->id, 'name' => 'Omar', 'email' => $this->omar->email],
            'plan' => ['id' => $plan->id, 'key' => $plan->key, 'name' => $plan->name], 'cost_micros' => 2000, 'calls' => 2, 'used' => 7, 'limit' => $plan->limit('ai_credits'),
        ])
        ->and($list[1]['used'])->toBe(0);
});

it('takes a month that can be shown', function (string $month) {
    panel()->getJson('/api/v1/admin/ai?month='.$month)->assertValidationFailed(['month'])->assertContract();
})->with(['2027-01', '2025-12', '0000-01', '2026-13', '2026-1', 'x', '2026-12-01', '']);

it('says how much one user used it', function () {
    ($this->job)();
    ($this->job)(['workspace_id' => null, 'kind' => 'onboarding']);
    ($this->job)(['created_at' => '2026-11-30 21:59:59']);
    $other = User::factory()->create();
    FakeClaude::install($this->omar);

    expect(panel()->getJson("/api/v1/admin/users/{$this->omar->id}/ai")->assertOk()->assertContract()->json('data'))
        ->toBe(['month' => '2026-12', 'cost_micros' => 2000, 'calls' => 2, 'has_agreed' => true])
        ->and(panel()->getJson("/api/v1/admin/users/{$other->id}/ai")->assertOk()->json('data'))
        ->toBe(['month' => '2026-12', 'cost_micros' => 0, 'calls' => 0, 'has_agreed' => false]);

    $other->forceFill(['purged_at' => now()])->save();
    panel()->getJson("/api/v1/admin/users/{$other->id}/ai")->assertNotFound()->assertContract();
});

it('changes the settings and keeps what they were in the audit log', function () {
    $patch = fn (array $body) => panel()->patchJson('/api/v1/admin/ai/settings', $body);
    ($this->job)(['cost_micros' => 2_000_000]);

    expect($patch(['monthly_limit_micros' => 1_500_000])->assertOk()->assertContract()->json('data'))
        ->toBe(['is_enabled' => true, 'monthly_limit_micros' => 1_500_000, 'is_paused' => true, 'paused_because' => 'limit', 'counted_micros' => null]);
    expect($patch(['is_enabled' => false, 'monthly_limit_micros' => null])->assertOk()->assertContract()->json('data'))
        ->toBe(['is_enabled' => false, 'monthly_limit_micros' => null, 'is_paused' => true, 'paused_because' => 'off', 'counted_micros' => null]);
    // Nothing new, nothing to keep.
    $patch(['is_enabled' => false])->assertOk();
    $patch([])->assertOk();

    $log = AdminAuditLog::query()->where('action', 'ai.settings_changed')->orderBy('id')->get();
    expect($log)->toHaveCount(2)
        ->and($log[0])->admin_id->toBe($this->admin->id)->changes->toBe(['monthly_limit_micros' => ['new' => 1_500_000, 'old' => null]])
        ->and($log[1]->changes)->toEqual(['is_enabled' => ['old' => true, 'new' => false], 'monthly_limit_micros' => ['old' => 1_500_000, 'new' => null]])
        ->and(AiSettings::query()->sole()->updated_by)->toBe($this->admin->id);
    panel()->getJson('/api/v1/admin/audit-log?filter[action]=ai.')->assertOk()->assertContract()->assertJsonCount(2, 'data');
});

it('refuses settings that make no sense', function (array $body, string $field) {
    panel()->patchJson('/api/v1/admin/ai/settings', $body)->assertValidationFailed([$field])->assertContract();
    expect(AiSettings::query()->count())->toBe(0);
})->with([
    [['is_enabled' => 'maybe'], 'is_enabled'], [['is_enabled' => null], 'is_enabled'],
    [['monthly_limit_micros' => 999_999], 'monthly_limit_micros'], [['monthly_limit_micros' => 10_000_000_001], 'monthly_limit_micros'],
    [['monthly_limit_micros' => 2_000_000.5], 'monthly_limit_micros'], [['monthly_limit_micros' => ['x']], 'monthly_limit_micros'],
]);

it('needs a recent second factor for a change', function () {
    signInToWeb(superAdmin(User::factory()->withTwoFactor()->create()));
    $this->travel(16)->minutes();

    panel()->getJson('/api/v1/admin/ai')->assertOk();
    panel()->patchJson('/api/v1/admin/ai/settings', ['is_enabled' => false])->assertApiError(403, 'two_factor_required')->assertContract();
});

it('works for the role of production, which row-level security applies to', function () {
    ($this->job)();
    ($this->credits)($this->studio, 7);
    RestrictedDatabaseRole::assume();

    expect(panel()->getJson('/api/v1/admin/ai')->assertOk()->json('data.workspaces.0'))->toMatchArray(['used' => 7])
        ->and(panel()->getJson('/api/v1/admin/ai')->json('data.total.messages'))->toBe(7);
    panel()->patchJson('/api/v1/admin/ai/settings', ['is_enabled' => false])->assertOk();
});

it('shows nothing of what anybody said or owns', function () {
    Accounts::make($this->studio, ['name' => 'Secret safe', 'type' => 'cash', 'currency' => 'EGP'], 987654321);
    $claude = FakeClaude::install($this->omar)->says('Secret answer')->says('Secret refusal', 'refusal');
    adminNewVisitor();
    foreach (['Secret question', 'Secret again'] as $text) {
        Tenants::as($this, $this->omar, $this->studio)->postJson('/api/v1/assistant/conversations', ['text' => $text])->assertCreated();
    }
    $this->flushHeaders();
    signInToWeb($this->admin);

    $said = json_encode([panel()->getJson('/api/v1/admin/ai')->assertOk()->json(), panel()->getJson("/api/v1/admin/users/{$this->omar->id}/ai")->assertOk()->json(),
        app(Platform::class)->across(fn () => DB::table('ai_jobs')->get()->all())]);

    expect($claude->requests)->toHaveCount(2)->and($said)->toContain('Omar freelance')->not->toContain('Secret')->not->toContain('9876543');
});
