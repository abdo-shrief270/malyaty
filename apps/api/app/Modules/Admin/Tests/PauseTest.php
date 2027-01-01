<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Admin\Actions\PauseModule;
use App\Modules\Admin\Actions\ResumeModule;
use App\Modules\Admin\Models\AdminAuditLog;
use App\Modules\Auth\Models\User;
use App\Modules\Entitlements\Models\ModulePause;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Entitlements\ModuleGate;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Scheduled\Models\ScheduledOccurrence;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\TimeTracking\Models\TimeEntry;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/../../Scheduled/Tests/Helpers.php';
require_once __DIR__.'/../../Projects/Tests/Helpers.php';

const PAUSED = ['ar' => 'هذه الميزة متوقفة مؤقتاً بينما نصلح شيئاً. ما سجلته محفوظ.', 'en' => 'This feature is resting while we fix something. What you recorded is safe.'];

beforeEach(function () {
    $this->pause = fn (string $module, ?string $ar = null, ?string $en = null) => app(PauseModule::class)->handle($this->admin ??= superAdmin(), $module, ['ar' => $ar, 'en' => $en]);
    $this->resume = fn (string $module) => app(ResumeModule::class)->handle($this->admin, $module);
    $this->client = fn (Workspace $workspace, $user = null, string $language = 'en') => Tenants::as($this, $user ?? $workspace->owner, $workspace)->withHeader('Accept-Language', $language);
});

it('pauses a feature and turns it back on', function () {
    $workspace = Tenants::workspace();
    Features::enable($workspace, 'scheduled');
    $admin = asSuperAdmin();
    $row = fn (): array => collect(panel()->getJson('/api/v1/admin/modules')->assertOk()->assertContract()->json('data'))->firstWhere('key', 'scheduled');
    expect($row()['pause'])->toBeNull();

    $this->travelTo('2026-12-31 14:20:00');
    $paused = panel()->postJson('/api/v1/admin/modules/scheduled/pause')->assertOk()->assertContract();
    $pause = ['since' => '2026-12-31T14:20:00Z', 'by' => ['id' => $admin->id, 'name' => $admin->name, 'email' => $admin->email], 'message' => PAUSED];
    expect($paused->json('data'))->toMatchArray(['key' => 'scheduled', 'workspaces_enabled' => 1, 'pause' => $pause])->and($row()['pause'])->toBe($pause)
        ->and(lastAudit('module.paused'))->toMatchArray(['subject_type' => 'module', 'subject_id' => 'scheduled', 'subject_label' => 'scheduled', 'admin_id' => $admin->id, 'changes' => ['message' => []]]);

    // Again: only what people read changes, and the language left out has the standard sentence.
    $this->travel(1)->hours();
    expect(panel()->postJson('/api/v1/admin/modules/scheduled/pause', ['message' => ['en' => '  Back at noon. ', 'ar' => ' ']])->assertOk()->assertContract()->json('data.pause'))
        ->toBe([...$pause, 'message' => ['ar' => PAUSED['ar'], 'en' => 'Back at noon.']]);
    panel()->postJson('/api/v1/admin/modules/scheduled/pause', ['message' => ['en' => 'Back at noon.']])->assertOk();
    expect(AdminAuditLog::query()->where('action', 'module.paused')->count())->toBe(2)->and(ModulePause::query()->count())->toBe(1);

    // The workspace's own switch is another thing, and support still sees and turns it.
    expect(collect(panel()->getJson('/api/v1/admin/workspaces/'.$workspace->id)->assertOk()->json('data.modules'))->firstWhere('key', 'scheduled')['state'])->toBe('enabled');

    expect(panel()->deleteJson('/api/v1/admin/modules/scheduled/pause')->assertOk()->assertContract()->json('data.pause'))->toBeNull()
        ->and(lastAudit('module.resumed')->changes)->toBe(['paused_at' => '2026-12-31T14:20:00Z']);
    panel()->deleteJson('/api/v1/admin/modules/scheduled/pause')->assertApiError(404, 'not_found')->assertContract();
    expect(AdminAuditLog::query()->where('action', 'module.resumed')->count())->toBe(1);
});

it('refuses what cannot be paused, and forged input', function () {
    asSuperAdmin();
    foreach (['transactions', 'entitlements', 'admin'] as $always) {
        panel()->postJson("/api/v1/admin/modules/{$always}/pause")->assertApiError(422, 'module_is_core')->assertContract()->assertJsonPath('error.details', ['module' => $always]);
    }
    panel()->postJson('/api/v1/admin/modules/nothing_here/pause')->assertApiError(404, 'not_found')->assertContract();
    panel()->deleteJson('/api/v1/admin/modules/nothing_here/pause')->assertApiError(404, 'not_found');
    foreach ([['message' => 'Hi'], ['message' => ['fr' => 'Salut']]] as $body) {
        panel()->postJson('/api/v1/admin/modules/scheduled/pause', $body)->assertValidationFailed(['message'])->assertContract();
    }
    foreach ([['x'], str_repeat('x', 201), 5, "a\0b", "a\x07b", "Two\nlines", "Two\u{2028}lines"] as $text) {
        panel()->postJson('/api/v1/admin/modules/scheduled/pause', ['message' => ['ar' => $text]])->assertValidationFailed(['message.ar']);
    }
    expect(ModulePause::query()->count())->toBe(0);
});

it('holds up everybody in every workspace at once, and lets them back in', function () {
    $first = Tenants::workspace();
    $second = Tenants::workspace();
    $viewer = Tenants::member($first, Role::VIEWER);
    $member = Tenants::member($second, Role::MEMBER);
    Features::enable($first, 'scheduled');
    Features::enable($second, 'scheduled');
    $people = [[$first, $first->owner], [$first, $viewer], [$second, $member]];
    $capabilities = fn (Workspace $workspace, $user, string $language = 'en'): array => ($this->client)($workspace, $user, $language)->getJson('/api/v1/me/capabilities')->assertOk()->assertContract()->json();
    $before = array_map(fn (array $who) => $capabilities(...$who), $people);
    expect(array_column($before[0]['nav'], 'key'))->toContain('scheduled');

    ($this->pause)('scheduled', ar: 'نعود ظهراً', en: 'Back at noon');
    foreach ($people as [$workspace, $user]) {
        ($this->client)($workspace, $user)->getJson('/api/v1/scheduled-items')->assertApiError(503, 'module_paused')->assertContract()
            ->assertJsonPath('error.details', ['module' => 'scheduled', 'message' => 'Back at noon'])->assertJsonPath('error.message', 'Back at noon');
        ($this->client)($workspace, $user, 'ar')->postJson('/api/v1/scheduled-items')->assertApiError(503, 'module_paused')->assertContract()->assertJsonPath('error.details.message', 'نعود ظهراً');

        $now = $capabilities($workspace, $user);
        expect($now['modules']['scheduled'])->toBe(['state' => 'unavailable', 'reason' => 'paused', 'message' => 'Back at noon'])
            ->and($capabilities($workspace, $user, 'ar')['modules']['scheduled']['message'])->toBe('نعود ظهراً')
            ->and(array_column($now['nav'], 'key'))->not->toContain('scheduled')
            ->and(array_column($now['nav_more'], 'module'))->not->toContain('scheduled')
            ->and(array_column($now['widgets'], 'key'))->not->toContain('upcoming');
        $listed = collect(($this->client)($workspace, $user)->getJson('/api/v1/modules')->assertOk()->assertContract()->json('data'));
        expect($listed->firstWhere('key', 'scheduled'))->toMatchArray(['state' => 'unavailable', 'reason' => 'paused', 'message' => 'Back at noon', 'enabled' => true])
            ->and($listed->firstWhere('key', 'transactions')['message'])->toBeNull();
        ($this->client)($workspace, $user)->getJson('/api/v1/transactions')->assertOk();
    }

    // Another message is another answer, too.
    ($this->pause)('scheduled');
    expect($capabilities($first, $viewer)['modules']['scheduled']['message'])->toBe(PAUSED['en'])->and($capabilities($first, $viewer, 'ar')['modules']['scheduled']['message'])->toBe(PAUSED['ar']);

    ($this->resume)('scheduled');
    foreach ($people as $i => [$workspace, $user]) {
        ($this->client)($workspace, $user)->getJson('/api/v1/scheduled-items')->assertOk();
        expect($capabilities($workspace, $user))->toEqual($before[$i]);
    }
});

it('says paused only of what would be on', function () {
    $off = Tenants::workspace();
    $notInPlan = Tenants::workspace();
    $hidden = Tenants::workspace();
    $noRight = Tenants::workspace();
    foreach ([$notInPlan, $hidden, $noRight] as $workspace) {
        Features::enable($workspace, 'scheduled');
    }
    // With what needs it.
    Features::disable($off, 'planning', 'calendar', 'forecast', 'credit_cards', 'scheduled');
    Features::plan($notInPlan, ['projects']);
    ($this->client)($hidden)->putJson('/api/v1/me/ui-prefs', ['hidden_modules' => ['scheduled']])->assertOk();
    $clerk = Tenants::member($noRight, Tenants::role($noRight, 'Clerk', ['transactions.view']));
    ($this->pause)('scheduled');

    $state = fn (Workspace $workspace, $user = null) => array_diff_key(($this->client)($workspace, $user)->getJson('/api/v1/me/capabilities')->json('modules.scheduled'), ['message' => true]);
    expect($state($off))->toBe(['state' => 'available'])
        ->and($state($notInPlan))->toBe(['state' => 'unavailable', 'reason' => 'plan'])
        ->and($state($noRight, $clerk))->toBe(['state' => 'unavailable', 'reason' => 'role'])
        ->and($state($hidden))->toBe(['state' => 'unavailable', 'reason' => 'paused']);
    foreach ([$off, $notInPlan] as $workspace) {
        ($this->client)($workspace)->getJson('/api/v1/scheduled-items')->assertApiError(403, 'module_disabled')->assertContract();
    }
});

it('stops people and not the machine', function () {
    $this->travelTo('2026-04-01 06:00:00');
    $workspace = Tenants::workspace(null, ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($workspace, 'scheduled', 'time_tracking');
    $account = Accounts::make($workspace, ['currency' => 'EGP']);
    $project = projectOf($workspace);
    $rent = repeatingItem($workspace, $account, ['posting_mode' => 'auto', 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-04-02']]);
    foreach (['scheduled', 'projects'] as $module) {
        ($this->pause)($module);
    }
    expect(Tenants::within($workspace, fn () => app(ModuleGate::class)->enabled('scheduled')))->toBeTrue();

    // The rent is recorded on its day.
    $this->travelTo('2026-04-02 06:00:00');
    $this->artisan('scheduled:process', ['--all' => true])->assertSuccessful();
    expect(Tenants::within($workspace, fn () => ScheduledOccurrence::query()->where('scheduled_item_id', $rent->id)->where('due_on', '2026-04-02')->sole()->transaction_id))->not->toBeNull();

    // What other modules record on a project keeps it: a transaction, also when it is only changed, and time.
    $client = fn () => ($this->client)($workspace);
    $client()->getJson('/api/v1/projects')->assertApiError(503, 'module_paused');
    $spent = $client()->postJson('/api/v1/transactions', ['type' => 'expense', 'account_id' => $account->id, 'amount' => ['amount' => 100, 'currency' => 'EGP'], 'occurred_on' => '2026-04-02', 'lines' => [['project_id' => $project->id]]])->assertCreated()->assertContract()->json('data.id');
    $client()->patchJson('/api/v1/transactions/'.$spent, ['description' => 'Paint', 'lines' => [['project_id' => $project->id]]])->assertOk();
    $client()->postJson('/api/v1/time-entries', ['project_id' => $project->id, 'minutes' => 30])->assertCreated()->assertContract();
    Tenants::within($workspace, fn () => expect(Transaction::query()->findOrFail($spent)->lines()->sole()->project_id)->toBe($project->id)->and(TimeEntry::query()->sole()->project_id)->toBe($project->id));
});

it('hides from the page of a project what a paused feature knows of it', function () {
    $workspace = Tenants::workspace(null, ['base_currency' => 'EGP']);
    Features::enable($workspace, 'time_tracking');
    $project = projectOf($workspace);
    $time = fn () => ($this->client)($workspace)->getJson('/api/v1/projects/'.$project->id)->assertOk()->assertContract()->json('data');
    $before = $time();
    ($this->pause)('time_tracking');
    expect($time())->not->toEqual($before);
    ($this->resume)('time_tracking');
    expect($time())->toEqual($before);
});

it('holds up an admin who acts as the user, and never the panel', function () {
    $workspace = Tenants::workspace();
    Features::enable($workspace, 'scheduled');
    asSuperAdmin();
    panel()->postJson('/api/v1/admin/modules/scheduled/pause')->assertOk();
    panel()->postJson('/api/v1/admin/impersonations', ['user_id' => $workspace->owner_id, 'reason' => 'Ticket 4411: nothing loads'])->assertCreated();
    panel()->withHeader('X-Workspace-Id', $workspace->id)->getJson('/api/v1/scheduled-items')->assertApiError(503, 'module_paused')->assertContract()->assertHeader('X-Impersonation', 'active');
    expect(panel()->withHeader('X-Workspace-Id', $workspace->id)->getJson('/api/v1/me/capabilities')->json('modules.scheduled.reason'))->toBe('paused');
    panel()->withoutHeader('X-Workspace-Id')->deleteJson('/api/v1/impersonation')->assertNoContent();
    panel()->getJson('/api/v1/admin/workspaces/'.$workspace->id)->assertOk();
    panel()->deleteJson('/api/v1/admin/modules/scheduled/pause')->assertOk();
});

it('works as the role the application has in production', function () {
    $workspace = Tenants::workspace();
    Features::enable($workspace, 'scheduled');
    asSuperAdmin();
    RestrictedDatabaseRole::assume();
    panel()->postJson('/api/v1/admin/modules/scheduled/pause')->assertOk();
    expect(capabilitiesOf($workspace)['modules']['scheduled']['reason'])->toBe('paused');
    panel()->deleteJson('/api/v1/admin/modules/scheduled/pause')->assertOk();
    expect(capabilitiesOf($workspace)['modules']['scheduled'])->toBe(['state' => 'enabled']);
});

it('says in the audit log only what is so when two admins are at it at once', function (string $theirs, string $message, int $entries) {
    // Two real connections: a second one sees only what is committed, so this leaves the transaction of the test.
    DB::rollBack();
    $admin = User::factory()->create();
    try {
        if (! str_starts_with($theirs, 'insert')) {
            app(PauseModule::class)->handle($admin, 'scheduled', ['ar' => null, 'en' => 'Before']);
        }
        AdminAuditLog::query()->delete();
        // The other one has answered the same module and is not finished yet.
        $other = Process::env(['TEST_DB' => json_encode([config('database.connections.pgsql'), $theirs])])->start([PHP_BINARY, '-r', <<<'PHP'
            [$db, $sql] = json_decode(getenv('TEST_DB'), true);
            $pdo = new PDO("pgsql:host={$db['host']};port={$db['port']};dbname={$db['database']}", $db['username'], $db['password']);
            $pdo->beginTransaction();
            $pdo->exec($sql);
            echo 'held';
            usleep(500_000);
            $pdo->commit();
            PHP]);
        $other->waitUntil(fn (string $type, string $output) => $output === 'held');

        app(PauseModule::class)->handle($admin, 'scheduled', ['ar' => null, 'en' => $message]);
        expect($other->wait()->errorOutput())->toBe('')
            ->and(ModulePause::query()->sole()->message_en)->toBe($message)
            ->and(AdminAuditLog::query()->where('action', 'module.paused')->count())->toBe($entries);
    } finally {
        ModulePause::query()->delete();
        AdminAuditLog::query()->delete();
        $admin->forceDelete();
    }
})->with([
    'turned back on' => ['delete from module_pauses', 'Mine', 1],
    'turned back on, with the same words' => ['delete from module_pauses', 'Before', 1],
    'paused' => ["insert into module_pauses (id, module_key, message_en, paused_at) values ('01jabcdefghjkmnpqrstvwxyz0', 'scheduled', 'Theirs', now())", 'Mine', 1],
    'paused with the same words' => ["insert into module_pauses (id, module_key, message_en, paused_at) values ('01jabcdefghjkmnpqrstvwxyz0', 'scheduled', 'Mine', now())", 'Mine', 0],
]);
