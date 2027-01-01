<?php

use App\Modules\Analytics\Models\ProductEvent;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Testing\Tenants;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    // Two hours before midnight in UTC, and the next day already in Cairo.
    $this->travelTo(CarbonImmutable::parse('2026-12-30 22:30', 'UTC'));
    $this->workspace = Tenants::workspace();
    $this->user = $this->workspace->owner;
    $this->client = fn () => Tenants::as($this, $this->user, $this->workspace);
    $this->send = fn (array ...$events) => $this->actingAs($this->user, 'sanctum')->postJson('/api/v1/events', ['events' => $events]);
});

describe('what the server writes', function () {
    it('counts a person once a day, in the days of the product and not of UTC', function () {
        ($this->client)()->getJson('/api/v1/accounts')->assertOk();
        ($this->client)()->getJson('/api/v1/accounts')->assertOk();
        expect(eventsWritten())->toBe([['app.used', $this->user->id, null, null, '2026-12-31']]);

        $this->travel(24)->hours();
        ($this->client)()->getJson('/api/v1/accounts')->assertOk();
        expect(array_column(eventsWritten(), 4))->toBe(['2026-12-31', '2027-01-01'])
            // The day, never the moment.
            ->and(ProductEvent::query()->oldest('occurred_at')->value('occurred_at')->toIso8601ZuluString())->toBe('2026-12-30T22:00:00Z');
    });

    it('counts a module when something is changed on a route of it, and not when it is read', function () {
        ($this->client)()->getJson('/api/v1/accounts')->assertOk();
        foreach (range(1, 2) as $n) {
            ($this->client)()->postJson('/api/v1/accounts', ['type' => 'cash', 'name' => "Secret drawer {$n}", 'currency' => 'EGP'])->assertCreated();
        }
        // A platform module is no feature somebody uses.
        ($this->client)()->patchJson("/api/v1/workspaces/{$this->workspace->id}", ['name' => 'New name'])->assertOk();

        expect(eventsWritten())->toBe([
            ['app.used', $this->user->id, null, null, '2026-12-31'],
            ['module.used', $this->user->id, $this->workspace->id, 'accounts', '2026-12-31'],
        ])->and(json_encode(DB::table('product_events')->get()))->not->toContain('Secret');
    });

    it('writes nothing for a guest, nor for a request that failed', function () {
        $this->getJson('/api/v1/me')->assertUnauthorized();
        ($this->client)()->postJson('/api/v1/accounts', [])->assertUnprocessable();
        ($this->client)()->getJson('/api/v1/accounts/01jaaaaaaaaaaaaaaaaaaaaaaa')->assertNotFound();
        $this->actingAs($this->user, 'sanctum')->getJson('/api/v1/admin/growth')->assertForbidden();

        expect(eventsWritten())->toBe([]);
    });

    it('writes nothing for the panel, whose people do not use the product there', function () {
        asSuperAdmin();
        DB::table('product_events')->delete();
        panel()->getJson('/api/v1/admin/growth')->assertOk();

        expect(eventsWritten())->toBe([]);
    });

    it('costs one query a day', function () {
        ($this->client)()->getJson('/api/v1/accounts')->assertOk();
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        ($this->client)()->getJson('/api/v1/accounts')->assertOk();
        expect(implode("\n", $queries))->not->toContain('product_events');

        // The cache forgot: the table does not.
        Cache::flush();
        ($this->client)()->getJson('/api/v1/accounts')->assertOk();
        expect(count(preg_grep('/product_events/', $queries)))->toBe(1)->and(eventsWritten())->toHaveCount(1);
    });

    it('never gets in the way of the request, and tries again after it could not write', function () {
        DB::statement('alter table product_events rename to elsewhere');
        DB::beginTransaction();
        ($this->client)()->getJson('/api/v1/accounts')->assertOk();
        DB::rollBack();
        DB::statement('alter table elsewhere rename to product_events');

        ($this->client)()->getJson('/api/v1/accounts')->assertOk();
        expect(eventsWritten())->toHaveCount(1);
    });

    it('writes nothing while a super-admin acts as the user', function () {
        $admin = asSuperAdmin();
        panel()->postJson('/api/v1/admin/impersonations', ['user_id' => $this->user->id, 'reason' => 'Ticket 4411: nothing loads'])->assertCreated();
        panel()->withHeader('X-Workspace-Id', $this->workspace->id)->postJson('/api/v1/accounts', ['type' => 'cash', 'name' => 'Cash', 'currency' => 'EGP'])->assertCreated();
        panel()->postJson('/api/v1/events', ['events' => [['name' => 'screen.opened', 'module' => 'reports']]])->assertApiError(403, 'impersonation_forbidden')->assertContract();
        panel()->deleteJson('/api/v1/impersonation')->assertSuccessful();
        expect(eventsWritten($this->user))->toBe([])->and(eventsWritten($admin))->toHaveCount(1);
    });

    it('writes with the rights the application has in production', function () {
        RestrictedDatabaseRole::assume();
        ($this->client)()->postJson('/api/v1/accounts', ['type' => 'cash', 'name' => 'Cash', 'currency' => 'EGP'])->assertCreated();
        ($this->send)(['name' => 'screen.opened', 'module' => 'reports', 'workspace_id' => $this->workspace->id])->assertStatus(202);
        expect(eventsWritten())->toHaveCount(3);
    });
});

describe('POST /events', function () {
    it('takes a batch, counts each module once a day and answers 202', function () {
        $here = $this->workspace->id;
        Features::enable($this->workspace, 'invoicing', 'projects', 'scheduled');
        $response = ($this->send)(
            ['name' => 'screen.opened', 'module' => 'reports', 'workspace_id' => $here, 'occurred_at' => '2026-12-30T22:10:00.000Z'],
            ['name' => 'screen.opened', 'module' => 'reports', 'workspace_id' => $here],
            ['name' => 'screen.opened', 'module' => 'reports'],
            // Without a network, two days ago in Cairo.
            ['name' => 'screen.opened', 'module' => 'invoicing', 'workspace_id' => $here, 'occurred_at' => '2026-12-29T12:00:00+02:00'],
            // Too old, and a clock that is wrong: now.
            ['name' => 'screen.opened', 'module' => 'projects', 'workspace_id' => $here, 'occurred_at' => '2026-12-28T20:00:00Z'],
            ['name' => 'screen.opened', 'module' => 'scheduled', 'workspace_id' => $here, 'occurred_at' => '2027-05-01T00:00:00Z'],
        )->assertStatus(202)->assertContract();
        expect($response->getContent())->toBe('');

        $written = array_map(fn (array $event) => array_slice($event, 2), array_filter(eventsWritten(), fn (array $event) => $event[0] === 'module.used'));
        expect(array_values($written))->toEqualCanonicalizing([
            [$here, 'invoicing', '2026-12-29'], [$here, 'projects', '2026-12-31'], [$here, 'reports', '2026-12-31'], [null, 'reports', '2026-12-31'], [$here, 'scheduled', '2026-12-31'],
        ]);

        // The same as what the server saw by itself.
        ($this->client)()->postJson('/api/v1/accounts', ['type' => 'cash', 'name' => 'Cash', 'currency' => 'EGP'])->assertCreated();
        $before = count(eventsWritten());
        ($this->send)(['name' => 'screen.opened', 'module' => 'accounts', 'workspace_id' => $here])->assertStatus(202);
        expect(eventsWritten())->toHaveCount($before);
    });

    it('leaves out a module that is not on in the workspace, and takes the rest', function () {
        $elsewhere = Tenants::workspace($this->user);
        Features::enable($elsewhere, 'invoicing');
        Features::enable($this->workspace, 'projects');
        Features::disable($this->workspace, 'projects');
        RestrictedDatabaseRole::assume();

        ($this->send)(
            ['name' => 'screen.opened', 'module' => 'invoicing', 'workspace_id' => $this->workspace->id],
            ['name' => 'screen.opened', 'module' => 'projects', 'workspace_id' => $this->workspace->id],
            ['name' => 'screen.opened', 'module' => 'reports', 'workspace_id' => $this->workspace->id],
            ['name' => 'screen.opened', 'module' => 'invoicing', 'workspace_id' => $elsewhere->id],
            // On no workspace's screen: nothing to ask.
            ['name' => 'screen.opened', 'module' => 'invoicing'],
        )->assertStatus(202)->assertContract();
        ($this->send)(['name' => 'screen.opened', 'module' => 'projects', 'workspace_id' => $this->workspace->id])->assertStatus(202)->assertContract();

        $used = array_values(array_filter(eventsWritten($this->user), fn (array $event) => $event[0] === 'module.used'));
        expect(array_map(fn (array $event) => [$event[2], $event[3]], $used))->toEqualCanonicalizing([[$this->workspace->id, 'reports'], [$elsewhere->id, 'invoicing'], [null, 'invoicing']]);
    });

    it('refuses what it does not know, and writes nothing of the batch then', function (array $event, string $field) {
        ($this->send)(['name' => 'screen.opened', 'module' => 'reports'], $event)->assertValidationFailed(["events.1.{$field}"])->assertContract();
        expect(eventsWritten())->toBe([]);
    })->with([
        [['name' => 'app.used', 'module' => 'reports'], 'name'],
        [['name' => ['screen.opened'], 'module' => 'reports'], 'name'],
        [['name' => 'screen.opened', 'module' => 'nothing'], 'module'],
        // No feature: a part of the platform.
        [['name' => 'screen.opened', 'module' => 'admin'], 'module'],
        [['name' => 'screen.opened'], 'module'],
        [['name' => 'screen.opened', 'module' => 'reports', 'occurred_at' => 'soon enough'], 'occurred_at'],
        [['name' => 'screen.opened', 'module' => 'reports', 'occurred_at' => 5], 'occurred_at'],
        [['name' => 'screen.opened', 'module' => 'reports', 'workspace_id' => "01jaaaaaaaaaaaaaaaaaaaaaa\0"], 'workspace_id'],
    ]);

    it('refuses a workspace the person is not, or no longer, an active member of', function () {
        $closed = Tenants::workspace($this->user);
        $closed->delete();
        $left = Tenants::workspace();
        Tenants::member($left, Role::MEMBER, $this->user);
        Tenants::within($left, fn () => WorkspaceMember::query()->where('user_id', $this->user->id)->update(['status' => WorkspaceMember::SUSPENDED]));

        foreach ([Tenants::workspace(), $closed, $left] as $workspace) {
            ($this->send)(['name' => 'screen.opened', 'module' => 'reports', 'workspace_id' => $workspace->id])->assertValidationFailed(['events.0.workspace_id']);
        }
        expect(eventsWritten())->toBe([]);
    });

    it('refuses a body that is no batch', function (mixed $events) {
        $this->actingAs($this->user, 'sanctum')->postJson('/api/v1/events', ['events' => $events])->assertStatus(422)->assertContract();
    })->with([[null], [[]], ['text'], [['a' => ['name' => 'screen.opened', 'module' => 'reports']]], [['text']], [array_fill(0, 51, ['name' => 'screen.opened', 'module' => 'reports'])]]);

    it('writes a full batch in one query, and is limited to 60 a minute', function () {
        Features::enable($this->workspace, 'invoicing');
        $modules = ['accounts', 'transactions', 'reports', 'contacts', 'invoicing'];
        $batch = array_map(fn (int $n) => ['name' => 'screen.opened', 'module' => $modules[$n % 5], 'workspace_id' => $this->workspace->id, 'occurred_at' => now()->subHours($n % 40)->toIso8601ZuluString()], range(0, 49));
        $writes = 0;
        DB::listen(function ($query) use (&$writes) {
            $writes += (int) str_contains($query->sql, 'product_events');
        });

        ($this->send)(...$batch)->assertStatus(202);
        // The batch, and that they used the app.
        expect($writes)->toBe(2);
        foreach (range(2, 60) as $ignored) {
            ($this->send)(...$batch)->assertStatus(202);
        }
        ($this->send)(...$batch)->assertApiError(429, 'rate_limited')->assertContract();
        expect($writes)->toBe(2);
    });
});

it('removes what is older than 400 days', function () {
    usedApp($this->user, '2025-11-26', '2025-11-25', '2026-12-31');

    $this->artisan('analytics:prune')->assertSuccessful();
    expect(array_column(eventsWritten(), 4))->toBe(['2025-11-26', '2026-12-31']);
});

it('keeps all of 400 days when the clocks go forward at midnight', function () {
    // The clocks in Cairo go forward at the start of 28 April 2028: 400 days before it there was one.
    $this->travelTo(CarbonImmutable::parse('2028-04-28 10:00', 'UTC'));
    usedApp($this->user, '2027-03-25', '2027-03-24');

    $this->artisan('analytics:prune')->assertSuccessful();
    expect(array_column(eventsWritten(), 4))->toBe(['2027-03-25']);
});

it('goes with the workspace', function () {
    usedModule($this->user, 'reports', '2026-12-31', $this->workspace);
    usedApp($this->user, '2026-12-31');
    $other = Tenants::workspace();
    usedModule($this->user, 'reports', '2026-12-31', $other);

    $other->forceDelete();
    expect(array_column(eventsWritten(), 2))->toEqualCanonicalizing([null, $this->workspace->id]);
});
