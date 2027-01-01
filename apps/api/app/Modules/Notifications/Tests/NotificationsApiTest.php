<?php

use App\Modules\Auth\Models\User;
use App\Modules\Contacts\Actions\CreateDue;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Notifications\Models\NotificationPreference;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/../../Admin/Tests/Helpers.php';

beforeEach(function () {
    $this->workspace = Tenants::workspace(attributes: ['type' => 'business', 'persona' => 'business']);
    $this->owner = $this->workspace->owner;
    /** That many notifications, the newest id first. */
    $this->notify = function (int $count, ?User $user = null, $workspace = null): array {
        $workspace ??= $this->workspace;
        $ids = [];
        foreach (range(1, $count) as $n) {
            $due = Tenants::within($workspace, fn () => app(CreateDue::class)->handle([...dueData(contactOf($workspace)), 'amount' => Money::of(100 * $n, 'EGP'), 'due_on' => now($workspace->timezone)->toDateString()]), as: $workspace->owner);
            tell($workspace, 'due.soon', $due->id, $due->due_on);
            array_unshift($ids, Tenants::within($workspace, fn () => Notification::query()->where('subject_id', $due->id)->when($user, fn ($query) => $query->where('user_id', $user->id))->firstOrFail()->id));
            usleep(1100); // Ids of one millisecond have no order.
        }

        return $ids;
    };
    $this->get = fn (string $path) => Tenants::as($this, $this->owner, $this->workspace)->getJson("/api/v1/notifications{$path}");
    $this->post = fn (string $path, array $body = []) => Tenants::as($this, $this->owner, $this->workspace)->postJson("/api/v1/notifications{$path}", $body);
});

it('lists the newest first, by pages, with how many are not read', function () {
    $ids = ($this->notify)(5);
    $first = ($this->get)('?limit=2')->assertOk()->assertContract();
    expect(array_column($first->json('data'), 'id'))->toBe(array_slice($ids, 0, 2))->and($first->json('meta.unread'))->toBe(5)
        ->and($first->json('data.0.amount'))->toBe(['amount' => 500, 'currency' => 'EGP']);
    $second = ($this->get)('?limit=10&cursor='.$first->json('meta.next_cursor'))->assertOk();
    expect(array_column($second->json('data'), 'id'))->toBe(array_slice($ids, 2))->and($second->json('meta.next_cursor'))->toBeNull();

    ($this->post)("/{$ids[1]}/read")->assertOk();
    expect(array_column(($this->get)('?filter[unread]=true')->assertContract()->json('data'), 'id'))->not->toContain($ids[1])->toHaveCount(4)
        ->and(array_column(($this->get)('?filter[unread]=false')->assertContract()->json('data'), 'id'))->toBe([$ids[1]]);
    foreach (['?cursor=abc', '?cursor='.base64_encode('{"id":null}'), '?filter[unread]=maybe', '?filter=x', '?limit=0'] as $query) {
        ($this->get)($query)->assertStatus(422)->assertContract();
    }
});

it('reads a page with as many queries as one row takes', function () {
    ($this->notify)(1);
    $count = function (): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        ($this->get)('')->assertOk();

        return count(DB::getQueryLog());
    };
    // The first request of a day notes that the app was used.
    $count();
    $one = $count();
    ($this->notify)(6);
    expect($count())->toBe($one);
});

it('marks one as read, and again without a change', function () {
    [$id] = ($this->notify)(1);
    $at = ($this->post)("/{$id}/read")->assertOk()->assertContract()->json('data.read_at');
    $this->travel(5)->minutes();
    expect($at)->not->toBeNull()->and(($this->post)('/'.Str::upper($id).'/read')->assertOk()->json('data.read_at'))->toBe($at);
    ($this->post)('/'.Str::lower((string) Str::ulid()).'/read')->assertNotFound()->assertContract();
});

it('marks all up to the newest one somebody saw', function () {
    $ids = ($this->notify)(4);
    expect(($this->post)('/read-all', ['up_to' => Str::upper($ids[1])])->assertOk()->assertContract()->json('data.unread'))->toBe(1)
        ->and(($this->get)('/summary')->assertOk()->assertContract()->json('data.unread'))->toBe(1)
        ->and(array_column(($this->get)('?filter[unread]=true')->json('data'), 'id'))->toBe([$ids[0]]);
    ($this->post)('/read-all', ['up_to' => 'x'])->assertValidationFailed(['up_to'])->assertContract();
    expect(($this->post)('/read-all')->assertOk()->json('data.unread'))->toBe(0);
});

it('shows and changes nobody else\'s', function () {
    $admin = Tenants::member($this->workspace, Role::ADMIN);
    [$mine] = ($this->notify)(1, $this->owner);
    $other = Tenants::workspace($this->owner);
    [$elsewhere] = ($this->notify)(1, $this->owner, $other);
    $as = fn (User $user) => Tenants::as($this, $user, $this->workspace);

    expect(array_column(listFor($admin, $this->workspace), 'id'))->not->toContain($mine)->toHaveCount(1);
    $as($admin)->postJson("/api/v1/notifications/{$mine}/read")->assertNotFound();
    $as($this->owner)->postJson("/api/v1/notifications/{$elsewhere}/read")->assertNotFound();
    $as($admin)->postJson('/api/v1/notifications/read-all')->assertOk();
    expect(($this->get)('/summary')->json('data.unread'))->toBe(1)->and(array_column(listFor($this->owner, $other), 'id'))->toBe([$elsewhere]);

    $stranger = User::factory()->create();
    foreach (['/notifications', '/notifications/summary', '/notification-preferences'] as $path) {
        $as($stranger)->getJson('/api/v1'.$path)->assertApiError(403, 'workspace_forbidden')->assertContract();
    }
    Auth::forgetGuards();
    $this->flushHeaders()->getJson('/api/v1/notifications')->assertUnauthorized()->assertContract();
});

it('marks nothing and changes nothing while support acts as the member', function () {
    [$id] = ($this->notify)(1);
    asSuperAdmin();
    panel()->postJson('/api/v1/admin/impersonations', ['user_id' => $this->owner->id, 'reason' => 'They asked for help'])->assertCreated();
    $as = fn () => panel()->withHeader('X-Workspace-Id', $this->workspace->id);
    expect($as()->postJson("/api/v1/notifications/{$id}/read")->assertOk()->assertContract()->json('data.read_at'))->toBeNull()
        ->and($as()->postJson('/api/v1/notifications/read-all')->assertOk()->assertContract()->json('data.unread'))->toBe(1);
    $as()->putJson('/api/v1/notification-preferences', ['days_before' => 7])->assertApiError(403, 'impersonation_forbidden')->assertContract();
});

it('offers what the member can be told about, with the defaults', function () {
    Features::enable($this->workspace, 'scheduled', 'invoicing');
    $of = fn (User $user, string $language = 'en') => Tenants::as($this, $user, $this->workspace)->withHeader('Accept-Language', $language)->getJson('/api/v1/notification-preferences')->assertOk()->assertContract()->json('data');
    $data = $of($this->owner);
    expect(array_map(fn (array $group) => [$group['key'], $group['push'], $group['email']], $data['groups']))->toBe([
        ['scheduled_soon', true, false], ['scheduled_due', true, false], ['scheduled_posted', false, false], ['dues', true, false], ['invoices', true, false], ['attachments', true, false],
    ])->and($data['groups'][0])->toMatchArray(['name' => 'Before a bill or rent', 'description' => '1 day before'])
        ->and($data['groups'][5]['description'])->toBe('14 days before they end')
        ->and(array_diff_key($data, ['groups' => 0]))->toBe(['days_before' => 1, 'hours' => ['from' => '09:00', 'to' => '21:00'], 'digests' => ['weekly' => false, 'monthly' => false], 'email' => ['is_verified' => true]])
        ->and($of($this->owner, 'ar')['groups'][3]['name'])->toBe('لك وعليك');

    // A viewer may act on nothing, and sees the papers of what they see.
    expect(array_column($of(Tenants::member($this->workspace, Role::VIEWER))['groups'], 'key'))->toBe(['attachments']);
    Features::disable($this->workspace, 'calendar', 'planning', 'forecast', 'scheduled');
    expect(array_column($of($this->owner)['groups'], 'key'))->toBe(['dues', 'invoices', 'attachments']);
    $this->owner->forceFill(['email_verified_at' => null])->save();
    expect($of($this->owner)['email'])->toBe(['is_verified' => false]);
});

it('changes only what is named, for this member in this workspace', function () {
    Features::enable($this->workspace, 'scheduled');
    $member = Tenants::member($this->workspace, Role::ADMIN);
    $put = fn (array $body) => Tenants::as($this, $this->owner, $this->workspace)->withHeader('Accept-Language', 'en')->putJson('/api/v1/notification-preferences', $body);
    $put(['groups' => [['key' => 'dues', 'push' => false]], 'digests' => ['weekly' => true]])->assertOk()->assertContract();
    $data = $put(['groups' => [['key' => 'dues', 'email' => true]], 'days_before' => 3])->assertOk()->assertContract()->json('data');
    $groups = array_column($data['groups'], null, 'key');
    expect($groups['dues'])->toMatchArray(['push' => false, 'email' => true])->and($groups['scheduled_soon'])->toMatchArray(['push' => true, 'email' => false, 'description' => '3 days before'])
        ->and($data['days_before'])->toBe(3)->and($data['digests'])->toBe(['weekly' => true, 'monthly' => false]);

    foreach ([[$member, $this->workspace], [$this->owner, Tenants::workspace($this->owner)]] as [$user, $workspace]) {
        $others = Tenants::as($this, $user, $workspace)->getJson('/api/v1/notification-preferences')->json('data');
        expect($others['days_before'])->toBe(1)->and($others['digests']['weekly'])->toBeFalse();
    }

    // The log says that it changed and not what: that is nobody else's business.
    $log = Tenants::within($this->workspace, fn () => ActivityLog::query()->where('action', 'notification_preferences.updated')->orderBy('id')->get());
    expect($log)->toHaveCount(2)->and($log[1]->changes)->toBe([])->and($log[1]->subject_type)->toBe('notification_preference')->and($log[1]->user_id)->toBe($this->owner->id);
    $put(['days_before' => 3, 'groups' => [['key' => 'dues', 'email' => true]]])->assertOk();
    expect(Tenants::within($this->workspace, fn () => ActivityLog::query()->where('action', 'notification_preferences.updated')->count()))->toBe(2);
});

it('refuses what makes no sense', function (array $body, string $field) {
    Tenants::as($this, $this->owner, $this->workspace)->putJson('/api/v1/notification-preferences', $body)->assertValidationFailed([$field])->assertContract();
    expect(Tenants::within($this->workspace, fn () => NotificationPreference::query()->count()))->toBe(0);
})->with([
    [['groups' => [['key' => 'nothing', 'push' => true]]], 'groups.0.key'],
    [['groups' => [['key' => 'digest.weekly', 'email' => true]]], 'groups.0.key'],
    [['groups' => [['key' => ['dues']]]], 'groups.0.key'],
    [['groups' => [['push' => true]]], 'groups.0.key'],
    [['groups' => [['key' => 'dues', 'push' => 'yes']]], 'groups.0.push'],
    [['groups' => array_fill(0, 51, ['key' => 'dues'])], 'groups'],
    [['groups' => 'dues'], 'groups'],
    [['days_before' => 4], 'days_before'],
    [['days_before' => null], 'days_before'],
    [['digests' => ['weekly' => 1]], 'digests.weekly'],
]);

it('shows and changes only the rows of the bound workspace', function (string $table) {
    $second = Tenants::workspace();
    foreach ([$this->workspace, $second] as $workspace) {
        ($this->notify)(1, workspace: $workspace);
        setPreference($workspace->owner, $workspace, ['days_before' => 7]);
    }
    RestrictedDatabaseRole::assume();
    $flags = DB::selectOne('select relrowsecurity, relforcerowsecurity from pg_class where relname = ?', [$table]);
    expect([$flags->relrowsecurity, $flags->relforcerowsecurity])->toBe([true, true])->and(DB::table($table)->count())->toBe(0);

    app(WorkspaceContext::class)->runAs($this->workspace, function () use ($table, $second) {
        expect(DB::table($table)->distinct()->pluck('workspace_id')->all())->toBe([$this->workspace->id])
            ->and(DB::table($table)->where('workspace_id', $second->id)->delete())->toBe(0)
            ->and(fn () => DB::transaction(fn () => DB::table($table)->update(['workspace_id' => $second->id])))->toThrow(fn (QueryException $e) => expect($e->getCode())->toBe('42501'));
    });
})->with(['notifications', 'notification_preferences']);
