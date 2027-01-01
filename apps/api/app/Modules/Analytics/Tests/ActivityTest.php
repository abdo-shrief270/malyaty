<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/../../Invoicing/Tests/Helpers.php';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-31 15:00', 'UTC'));
    $this->omar = joinedAt('2026-11-22 12:10', ['email_verified_at' => null]);
    asSuperAdmin();
    $this->activity = fn (string $of): array => panel()->getJson("/api/v1/admin/{$of}/activity")->assertOk()->assertContract()->json('data');
});

it('says when somebody was here, how far they got and what they use', function () {
    expect(($this->activity)("users/{$this->omar->id}"))->toMatchArray([
        'last_seen_on' => null, 'last_seen_at' => null, 'modules' => [],
        'steps' => [['key' => 'signed_up', 'at' => '2026-11-22T10:10:00Z'], ['key' => 'email_confirmed', 'at' => null], ['key' => 'workspace_ready', 'at' => null], ['key' => 'first_transaction', 'at' => null]],
    ]);

    $at = fn (string $moment) => $this->travelTo(CarbonImmutable::parse($moment, 'UTC'));
    $at('2026-12-01 10:00');
    $workspace = Tenants::workspace($this->omar, ['type' => 'personal', 'persona' => 'freelancer']);
    $account = Accounts::make($workspace);
    Transactions::expense($workspace, $account, data: ['status' => 'draft']);
    $at('2026-12-02 10:00');
    Transactions::expense($workspace, $account);
    $contact = contactOf($workspace);
    $at('2026-12-03 08:05');
    Features::enable($workspace, 'invoicing');
    invoiceOf($workspace, ['contact_id' => $contact->id]);
    $at('2026-12-04 08:05');
    invoiceOf($workspace, ['contact_id' => $contact->id], isIssued: true);
    $this->omar->forceFill(['email_verified_at' => '2026-11-22 10:12:00'])->save();
    $this->omar->devices()->create(['platform' => 'android', 'name' => 'Samsung', 'last_seen_at' => '2026-12-30 22:30:00']);
    usedApp($this->omar, '2026-12-01', '2026-12-02', '2026-12-30');
    usedModule($this->omar, 'reports', '2026-12-02', $workspace);
    usedModule($this->omar, 'reports', '2026-12-30', $workspace);
    usedModule($this->omar, 'invoicing', '2026-12-04');
    usedModule($workspace->owner, 'transactions', '2026-12-30', $workspace);
    usedModule(Tenants::member($workspace), 'accounts', '2026-12-29', $workspace);
    $at('2026-12-31 15:00');

    RestrictedDatabaseRole::assume();
    $activity = ($this->activity)("users/{$this->omar->id}");
    expect($activity['last_seen_at'])->toBe('2026-12-30T22:30:00Z')
        // Half past midnight in Cairo.
        ->and($activity['last_seen_on'])->toBe('2026-12-31')
        ->and($activity['days'])->toHaveCount(30)->and($activity['days'][0])->toBe(['date' => '2026-12-02', 'used' => true])
        ->and($activity['days'][29])->toBe(['date' => '2026-12-31', 'used' => false])
        ->and(count(array_filter(array_column($activity['days'], 'used'))))->toBe(2)
        ->and($activity['steps'])->toBe([
            ['key' => 'signed_up', 'at' => '2026-11-22T10:10:00Z'], ['key' => 'email_confirmed', 'at' => '2026-11-22T10:12:00Z'], ['key' => 'workspace_ready', 'at' => '2026-12-01T10:00:00Z'],
            ['key' => 'first_transaction', 'at' => '2026-12-02T10:00:00Z'], ['key' => 'first_invoice', 'at' => '2026-12-04T08:05:00Z'],
        ])
        ->and($activity['modules'])->toBe([['key' => 'reports', 'last_used_on' => '2026-12-30'], ['key' => 'transactions', 'last_used_on' => '2026-12-30'], ['key' => 'invoicing', 'last_used_on' => '2026-12-04']]);

    // Everybody in the workspace, and nothing from outside it.
    expect(($this->activity)("workspaces/{$workspace->id}"))->toBe(['last_used_on' => '2026-12-30', 'modules' => [
        ['key' => 'reports', 'last_used_on' => '2026-12-30'], ['key' => 'transactions', 'last_used_on' => '2026-12-30'], ['key' => 'accounts', 'last_used_on' => '2026-12-29'],
    ]]);
});

it('does not take the support that acted as somebody for them', function () {
    panel()->postJson('/api/v1/admin/impersonations', ['user_id' => $this->omar->id, 'reason' => 'Ticket 4411: nothing loads'])->assertCreated();
    panel()->getJson('/api/v1/me')->assertOk();
    panel()->deleteJson('/api/v1/impersonation')->assertSuccessful();

    expect(($this->activity)("users/{$this->omar->id}"))->toMatchArray(['last_seen_on' => null, 'last_seen_at' => null]);
});

it('shows thirty days in which the clocks go forward at midnight', function () {
    $this->travelTo(CarbonImmutable::parse('2027-04-30 09:00', 'UTC'));
    asSuperAdmin();
    usedApp($this->omar, '2027-04-01', '2027-04-30');
    $days = ($this->activity)("users/{$this->omar->id}")['days'];
    expect($days)->toHaveCount(30)->and($days[0])->toBe(['date' => '2027-04-01', 'used' => true])->and($days[29])->toBe(['date' => '2027-04-30', 'used' => true]);
});

it('does not take an invoice that support issued for theirs', function () {
    $workspace = Tenants::workspace($this->omar, ['persona' => 'freelancer']);
    Features::enable($workspace, 'invoicing');
    $contact = contactOf($workspace);
    asSupport(superAdmin(), fn () => invoiceOf($workspace, ['contact_id' => $contact->id], isIssued: true));
    expect(array_column(($this->activity)("users/{$this->omar->id}")['steps'], 'key'))->not->toContain('first_invoice');

    invoiceOf($workspace, ['contact_id' => $contact->id], isIssued: true);
    expect(array_column(($this->activity)("users/{$this->omar->id}")['steps'], 'key'))->toContain('first_invoice');
});

it('finds suspended people and closed workspaces, not who is gone', function () {
    $workspace = Tenants::workspace($this->omar);
    $workspace->delete();
    $this->omar->delete();
    expect(($this->activity)("workspaces/{$workspace->id}"))->toBe(['last_used_on' => null, 'modules' => []]);
    ($this->activity)("users/{$this->omar->id}");

    $this->omar->forceFill(['purged_at' => now()])->save();
    foreach (["users/{$this->omar->id}", 'users/01jaaaaaaaaaaaaaaaaaaaaaaa', 'users/x', 'workspaces/01jaaaaaaaaaaaaaaaaaaaaaaa'] as $of) {
        panel()->getJson("/api/v1/admin/{$of}/activity")->assertApiError(404, 'not_found')->assertContract();
    }
});

it('never says what somebody recorded', function () {
    $workspace = Tenants::workspace($this->omar, ['name' => 'Hidden name']);
    $account = Accounts::make($workspace, ['name' => 'Secret safe', 'visibility' => 'private']);
    Transactions::expense($workspace, $account, 987_654_321, ['description' => 'Secret present']);
    $this->travel(1)->minutes();
    Tenants::as($this, $this->omar, $workspace)->postJson('/api/v1/accounts', ['type' => 'cash', 'name' => 'Secret drawer', 'currency' => 'EGP'])->assertCreated();
    adminNewVisitor();
    asSuperAdmin();

    foreach (['growth', "users/{$this->omar->id}/activity", "workspaces/{$workspace->id}/activity"] as $url) {
        $answer = panel()->getJson("/api/v1/admin/{$url}")->assertOk()->getContent();
        expect($answer)->toContain('accounts')->not->toContain('Secret')->not->toContain('Hidden')->not->toContain('987654321')->not->toContain($account->id)->not->toContain($this->omar->email);
    }
    expect(json_encode(DB::table('product_events')->get()))->not->toContain('Secret')->not->toContain('987654321');
});
