<?php

use App\Modules\Admin\Models\AdminAuditLog;
use App\Modules\Admin\Models\Impersonation;
use App\Modules\Admin\Support\AdminAudit;
use App\Modules\Auth\Models\User;
use App\Modules\Entitlements\Models\Plan;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/Helpers.php';

/** An entry as an action would have written it. */
function auditEntry(string $action, ?User $admin = null, User|Plan|null $subject = null, array $changes = []): AdminAuditLog
{
    return app(AdminAudit::class)->record($admin, $action, $subject, $changes);
}

function auditActions(TestResponse $response): array
{
    return array_column($response->assertOk()->assertContract()->json('data'), 'action');
}

it('lists what was changed, newest first, in words', function () {
    $admin = asSuperAdmin(User::factory()->create(['name' => 'Salma', 'email' => 'salma@example.com']));
    $user = User::factory()->create(['email' => 'user@example.com']);
    $this->travel(1)->minutes();
    panel()->withHeader('User-Agent', 'PanelBrowser/1.0')->postJson("/api/v1/admin/users/{$user->id}/suspend", ['reason' => 'Chargeback fraud'])->assertOk();

    $response = panel()->getJson('/api/v1/admin/audit-log')->assertOk()->assertContract();

    expect(auditActions($response))->toBe(['user.suspended', 'super_admin.granted'])
        ->and($response->json('data.0'))->toMatchArray([
            'admin' => ['id' => $admin->id, 'name' => 'Salma', 'email' => 'salma@example.com'],
            'summary' => __('admin::audit.actions.user.suspended'),
            'subject' => ['type' => 'user', 'id' => $user->id, 'label' => 'user@example.com'],
            'ip' => '127.0.0.1', 'user_agent' => 'PanelBrowser/1.0',
        ])
        ->and($response->json('data.0.changes.reason'))->toBe('Chargeback fraud')
        // Granted from the console: nobody's browser.
        ->and($response->json('data.1'))->toMatchArray(['admin' => null, 'ip' => null, 'user_agent' => null]);

    $arabic = panel()->withHeader('Accept-Language', 'ar')->getJson('/api/v1/admin/audit-log');
    expect($arabic->json('data.0.summary'))->toBe(__('admin::audit.actions.user.suspended', locale: 'ar'));
});

it('pages with a cursor', function () {
    $admin = asSuperAdmin();
    foreach (range(1, 5) as $ignored) {
        auditEntry('plan.updated', $admin);
    }

    $seen = [];
    $cursor = '';
    do {
        $page = panel()->getJson('/api/v1/admin/audit-log?limit=2&cursor='.$cursor)->assertOk()->assertContract();
        $seen = [...$seen, ...array_column($page->json('data'), 'id')];
        $cursor = $page->json('meta.next_cursor');
    } while ($cursor !== null);

    expect($seen)->toHaveCount(6)->and($seen)->toBe(AdminAuditLog::query()->orderByDesc('id')->pluck('id')->all());
    panel()->getJson('/api/v1/admin/audit-log?cursor=nonsense')->assertValidationFailed(['cursor'])->assertContract();
});

it('filters by admin, action, subject and time', function () {
    $this->travelTo('2026-12-01 09:00:00');
    $admin = asSuperAdmin();
    $colleague = superAdmin();
    AdminAuditLog::query()->delete();
    $user = User::factory()->create();
    $plan = Plan::query()->firstOrFail();

    auditEntry('user.suspended', $admin, $user);
    $this->travelTo('2026-12-02 23:30:00');
    auditEntry('impersonation.started', $colleague, $user);
    $this->travelTo('2026-12-03 10:00:00');
    auditEntry('impersonation.stopped', $colleague, $user);
    auditEntry('plan.updated', $admin, $plan);

    $get = fn (string $query): array => auditActions(panel()->getJson('/api/v1/admin/audit-log?'.$query));

    expect($get('filter[admin_id]='.$colleague->id))->toBe(['impersonation.stopped', 'impersonation.started'])
        ->and($get('filter[action]=user.suspended'))->toBe(['user.suspended'])
        ->and($get('filter[action]=impersonation.'))->toBe(['impersonation.stopped', 'impersonation.started'])
        ->and($get('filter[action]=impersonation'))->toBe([])
        ->and($get('filter[subject_type]=plan'))->toBe(['plan.updated'])
        ->and($get('filter[subject_type]=user&filter[subject_id]='.$user->id.'&filter[admin_id]='.$admin->id))->toBe(['user.suspended'])
        ->and($get('filter[created_at][to]=2026-12-02'))->toBe(['impersonation.started', 'user.suspended'])
        ->and($get('filter[created_at][from]=2026-12-02&filter[created_at][to]=2026-12-02'))->toBe(['impersonation.started'])
        ->and($get('filter[created_at][from]=2026-12-03T00:00:00Z'))->toHaveCount(2);

    panel()->getJson('/api/v1/admin/audit-log?filter[subject_type]=ship')->assertValidationFailed(['filter.subject_type'])->assertContract();
    panel()->getJson('/api/v1/admin/audit-log?filter[created_at][from]=soon')->assertValidationFailed(['filter.created_at.from']);
});

it('has a sentence in both languages for every action the module writes', function () {
    $written = [];
    foreach (glob(dirname(__DIR__).'/Actions/*.php') ?: [] as $file) {
        preg_match_all('/\'((?:super_admin|user|workspace|plan|module|impersonation)\.[a-z_]+)\'/', (string) file_get_contents($file), $found);
        $written = [...$written, ...$found[1]];
    }
    $flat = fn (string $locale): array => array_keys(Arr::dot(require dirname(__DIR__)."/lang/{$locale}/audit.php"));

    expect(array_unique($written))->toHaveCount(21);
    foreach (array_unique($written) as $action) {
        expect($flat('en'))->toContain('actions.'.$action)->and($flat('ar'))->toContain('actions.'.$action);
    }
    foreach (['audit', 'errors', 'validation', 'impersonation'] as $file) {
        $keys = fn (string $locale): array => array_keys(Arr::dot(require dirname(__DIR__)."/lang/{$locale}/{$file}.php"));
        expect($keys('ar'))->toBe($keys('en'));
    }
});

it('keeps no secret, whatever was changed', function () {
    $user = User::factory()->withTwoFactor()->create();
    $token = deviceTokenOf(User::factory()->create());
    $admin = asSuperAdmin();
    panel()->postJson('/api/v1/admin/impersonations', ['user_id' => $user->id, 'reason' => 'Ticket 4411: nothing loads'])->assertCreated();
    panel()->deleteJson('/api/v1/impersonation')->assertNoContent();
    panel()->postJson("/api/v1/admin/users/{$user->id}/sign-out")->assertOk();

    $everything = (string) json_encode(AdminAuditLog::query()->get()).json_encode(Impersonation::query()->get());
    $user->refresh();
    foreach ([$user->password, $user->two_factor_secret, $user->getRememberToken(), 'recovery-one', $token, $admin->password, app('session')->getId()] as $secret) {
        expect($secret)->not->toBeEmpty();
        expect($everything)->not->toContain((string) $secret);
    }
});

it('keeps an entry after its admin and its subject are gone', function () {
    $gone = superAdmin();
    $subject = User::factory()->create(['email' => 'gone@example.com']);
    asSuperAdmin();
    AdminAuditLog::query()->delete();
    auditEntry('user.restored', $gone, $subject);
    $gone->forceDelete();
    $subject->forceDelete();

    panel()->getJson('/api/v1/admin/audit-log')->assertOk()->assertContract()
        ->assertJsonPath('data.0.admin', null)->assertJsonPath('data.0.subject.label', 'gone@example.com');
});

it('is a platform table, apart from the workspaces\' own activity logs', function () {
    expect(Schema::hasColumn('admin_audit_log', 'workspace_id'))->toBeFalse()
        ->and(Schema::hasColumn('admin_impersonations', 'workspace_id'))->toBeFalse();

    // Written from the console, inside a workspace: there is no request whose address it could keep.
    $entry = Tenants::within(Tenants::workspace(), fn () => app()->makeWith(AdminAudit::class, ['request' => new Request])->record(null, 'plan.updated'));
    expect($entry->refresh()->admin_id)->toBeNull()->and($entry->ip)->toBeNull();
});
