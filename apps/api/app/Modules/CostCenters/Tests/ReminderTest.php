<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\CostCenters\Actions\AnnounceDueReminders;
use App\Modules\CostCenters\Events\AssetReminderDue;
use App\Modules\CostCenters\Jobs\AnnounceReminders;
use App\Modules\CostCenters\Models\AssetReminder;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/../../Reports/Tests/Helpers.php';
require_once __DIR__.'/../../Scheduled/Tests/Helpers.php';

beforeEach(function () {
    Carbon::setTestNow('2027-01-12 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($this->workspace, 'cost_centers');
    $this->car = carOf($this->workspace);
    $this->path = "/api/v1/cost-centers/{$this->car->id}/reminders";
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
    $this->at = fn (int $odometer, string $day = '2027-01-12') => fuelLogOf($this->workspace, $this->car, ['odometer' => $odometer, 'logged_on' => $day]);
    $this->done = fn (string $id, array $data = []) => ($this->client)()->postJson("{$this->path}/{$id}/done", $data);
    $this->list = fn () => ($this->client)()->getJson($this->path)->assertOk()->assertContract()->json('data');
    $this->raised = [];
    Event::listen(AssetReminderDue::class, function (AssetReminderDue $event) {
        $this->raised[] = Tenants::within($this->workspace, fn () => AssetReminder::query()->findOrFail($event->reminderId)->title);
    });
    $this->announce = function (): array {
        $this->raised = [];
        Tenants::within($this->workspace, fn () => app(AnnounceDueReminders::class)->handle());

        return $this->raised;
    };
});

it('makes, lists, changes and deletes a reminder', function () {
    $created = ($this->client)()->postJson($this->path, ['title' => 'Insurance', 'due_on' => '2027-03-10', 'repeat_months' => 12, 'amount' => money(1800000), 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2027-03-01']])->assertCreated()->assertContract();
    $id = $created->json('data.id');
    expect($created->json('data'))->toBe([
        'id' => $id, 'cost_center' => ['id' => $this->car->id, 'name' => 'Nissan Sunny', 'type' => 'vehicle'], 'title' => 'Insurance', 'state' => 'coming', 'due_on' => '2027-03-10', 'days_left' => 57,
        'due_odometer' => null, 'distance_left' => null, 'repeat_months' => 12, 'repeat_distance' => null, 'amount' => money(1800000), 'scheduled_item' => null, 'last_done_on' => null, 'last_done_odometer' => null,
        'snoozed_until' => null, 'can' => ['update' => true, 'delete' => true, 'complete' => true], 'created_at' => '2027-01-12T10:00:00Z',
    ])->and(($this->list)())->toBe([$created->json('data')]);
    $patch = fn (array $data) => ($this->client)()->patchJson("{$this->path}/{$id}", $data);
    $patch(['amount' => null, 'due_odometer' => 5000, 'repeat_months' => null, 'title' => 'Oil'])->assertOk()->assertContract()->assertJsonPath('data.amount', null)->assertJsonPath('data.distance_left', null);
    $patch(['title' => 'Oil'])->assertOk();
    $patch(['due_on' => null, 'amount' => money(5, 'USD')])->assertOk()->assertJsonPath('data.amount', money(5, 'USD'));
    expect(logOf($this->workspace, $id)->pluck('action')->all())->toBe(['asset_reminder.created', 'asset_reminder.updated', 'asset_reminder.updated']);
    ($this->client)()->deleteJson("{$this->path}/{$id}")->assertNoContent()->assertContract();
    foreach ([['patchJson', ''], ['deleteJson', ''], ['postJson', '/done']] as [$method, $path]) {
        ($this->client)()->{$method}("{$this->path}/{$id}{$path}")->assertApiError(404, 'not_found')->assertContract();
    }
});

it('refuses bad input', function (array $data, string $field) {
    ($this->client)()->postJson($this->path, ['title' => 'X', 'due_on' => '2027-03-10', ...$data])->assertValidationFailed([$field])->assertContract();
    ($this->client)()->patchJson("{$this->path}/".reminderOf($this->workspace, $this->car)->id, $data)->assertValidationFailed([$field])->assertContract();
})->with([
    'no title' => [['title' => ''], 'title'],
    'neither day nor odometer' => [['due_on' => null], 'due_on'],
    'a day that is none' => [['due_on' => '2027-02-30'], 'due_on'],
    'an odometer of zero' => [['due_odometer' => 0], 'due_odometer'],
    'every no months' => [['repeat_months' => 0], 'repeat_months'],
    'every eleven years' => [['repeat_months' => 132], 'repeat_months'],
    'by distance without an odometer' => [['repeat_distance' => 5000], 'repeat_distance'],
    'by months without a day' => [['repeat_months' => 2, 'due_on' => null, 'due_odometer' => 5], 'repeat_months'],
    'no money' => [['amount' => ['amount' => 0, 'currency' => 'EGP']], 'amount'],
    'an item that is not there' => [['scheduled_item_id' => '01jabcdefghjkmnpqrstvwxyz1'], 'scheduled_item_id'],
]);

it('says how near it is, the nearest first', function () {
    ($this->at)(10000);
    foreach ([
        ['far day', ['due_on' => '2027-02-12']], ['today', ['due_on' => '2027-01-12']], ['yesterday', ['due_on' => '2027-01-11']], ['reached', ['due_on' => null, 'due_odometer' => 10000]],
        ['passed', ['due_on' => null, 'due_odometer' => 9500]], ['in 200 km', ['due_on' => null, 'due_odometer' => 10200]], ['in six days', ['due_on' => '2027-01-18']],
        ['both, and the distance comes first', ['due_on' => '2028-01-01', 'due_odometer' => 10120]], ['both, and the day has passed', ['due_on' => '2027-01-10', 'due_odometer' => 99999]],
    ] as [$title, $data]) {
        reminderOf($this->workspace, $this->car, ['title' => $title, ...$data]);
    }
    $finished = reminderOf($this->workspace, $this->car, ['title' => 'finished', 'due_on' => '2026-01-01']);
    ($this->done)($finished->id)->assertOk();
    $asleep = reminderOf($this->workspace, $this->car, ['title' => 'put off', 'due_on' => '2026-01-01']);
    ($this->client)()->postJson("{$this->path}/{$asleep->id}/snooze", ['until' => '2027-01-20'])->assertOk()->assertContract()->assertJsonPath('data.state', 'snoozed')->assertJsonPath('data.snoozed_until', '2027-01-20')->assertJsonPath('data.days_left', -376);

    $rows = ($this->list)();
    expect(array_map(fn (array $row) => [$row['title'], $row['state'], $row['days_left'], $row['distance_left']], $rows))->toBe([
        ['passed', 'late', null, -500], ['both, and the day has passed', 'late', -2, 89999], ['yesterday', 'late', -1, null], ['today', 'due', 0, null], ['reached', 'due', null, 0],
        ['both, and the distance comes first', 'coming', 354, 120], ['in 200 km', 'coming', null, 200], ['in six days', 'coming', 6, null], ['put off', 'snoozed', -376, null], ['far day', 'coming', 31, null],
        ['finished', 'done', null, null],
    ]);

    // The widget has five of them, without what is done or put off.
    $widget = fn () => widgetFor($this, $this->workspace, $this->workspace->owner, 'asset_reminders');
    $other = carOf($this->workspace, ['name' => 'Van']);
    reminderOf($this->workspace, $other, ['title' => 'Of the van', 'due_on' => '2026-06-01']);
    expect(array_column($widget()['reminders'], 'title'))->toBe(['Of the van', 'passed', 'both, and the day has passed', 'yesterday', 'today'])->and($widget()['count'])->toBe(10);
    ($this->client)()->patchJson("/api/v1/cost-centers/{$other->id}", ['is_archived' => true])->assertOk();
    expect($widget()['count'])->toBe(9)->and(array_column($widget()['reminders'], 'title'))->not->toContain('Of the van');
    Carbon::setTestNow('2027-01-20 10:00:00');
    expect($widget()['count'])->toBe(10)->and(array_column($widget()['reminders'], 'title')[0])->toBe('put off')->and(($this->list)()[0])->toMatchArray(['state' => 'late', 'snoozed_until' => null]);
});

it('moves on from the day of doing it, also over the end of a month', function (int $months, string $doneOn, string $next) {
    Carbon::setTestNow('2028-12-31 10:00:00');
    $id = reminderOf($this->workspace, $this->car, ['due_on' => '2027-01-31', 'repeat_months' => $months])->id;
    ($this->done)($id, ['done_on' => $doneOn])->assertOk()->assertContract()->assertJsonPath('data.due_on', $next)->assertJsonPath('data.last_done_on', $doneOn);
})->with([[1, '2027-01-31', '2027-02-28'], [1, '2027-02-28', '2027-03-28'], [1, '2028-01-31', '2028-02-29'], [12, '2028-02-29', '2029-02-28'], [3, '2027-11-30', '2028-02-29'], [6, '2027-08-31', '2028-02-29'], [1, '2027-12-31', '2028-01-31']]);

it('moves on by distance, or by both', function () {
    ($this->at)(10000, '2027-01-05');
    ($this->at)(10400, '2027-01-10');
    $oil = reminderOf($this->workspace, $this->car, ['due_on' => '2027-02-01', 'due_odometer' => 10300, 'repeat_months' => 6, 'repeat_distance' => 5000])->id;
    // The odometer of that day, when nobody says another.
    ($this->done)($oil, ['done_on' => '2027-01-06'])->assertOk()->assertJsonPath('data.due_on', '2027-07-06')->assertJsonPath('data.due_odometer', 15000)->assertJsonPath('data.last_done_odometer', 10000);
    ($this->done)($oil, ['odometer' => 10399])->assertValidationFailed(['odometer'])->assertContract()->assertJsonPath('error.details.neighbour', ['logged_on' => '2027-01-10', 'odometer' => 10400]);
    ($this->done)($oil, ['odometer' => 10450])->assertOk()->assertJsonPath('data.due_odometer', 15450)->assertJsonPath('data.due_on', '2027-07-12');
    ($this->done)($oil, ['done_on' => '2027-01-11'])->assertValidationFailed(['done_on'])->assertContract();
    ($this->done)($oil, ['done_on' => '2027-01-13'])->assertValidationFailed(['done_on']);

    // Only what repeats stays.
    $one = reminderOf($this->workspace, $this->car, ['due_on' => '2027-02-01', 'due_odometer' => 10300, 'repeat_distance' => 5000])->id;
    ($this->done)($one)->assertOk()->assertJsonPath('data.due_on', null)->assertJsonPath('data.due_odometer', 15400);

    // Nobody has written down an odometer yet.
    $van = carOf($this->workspace);
    $first = reminderOf($this->workspace, $van, ['due_on' => null, 'due_odometer' => 5, 'repeat_distance' => 5])->id;
    ($this->client)()->postJson("/api/v1/cost-centers/{$van->id}/reminders/{$first}/done")->assertValidationFailed(['odometer']);
    ($this->client)()->postJson("/api/v1/cost-centers/{$van->id}/reminders/{$first}/done", ['odometer' => 7])->assertOk()->assertJsonPath('data.due_odometer', 12);
});

it('never moves a distance back', function () {
    ($this->at)(10000, '2027-01-05');
    $oil = reminderOf($this->workspace, $this->car, ['due_on' => null, 'due_odometer' => 10300, 'repeat_distance' => 5000])->id;
    // The garage read it, and nobody wrote a log.
    ($this->done)($oil, ['odometer' => 10450])->assertOk()->assertJsonPath('data.due_odometer', 15450);
    $done = ($this->done)($oil)->assertOk()->assertJsonPath('data.last_done_odometer', 10450)->assertJsonPath('data.due_odometer', 15450);
    ($this->done)($oil, ['odometer' => 10449])->assertValidationFailed(['odometer'])->assertContract();
    expect(($this->list)())->toBe([$done->json('data')]);
    ($this->at)(10500);
    ($this->done)($oil)->assertOk()->assertJsonPath('data.due_odometer', 15500);

    // One that was mistyped is put right by saying when it is due next.
    ($this->done)($oil, ['odometer' => 105000])->assertOk()->assertJsonPath('data.due_odometer', 110000);
    ($this->client)()->patchJson("{$this->path}/{$oil}", ['due_odometer' => 15500])->assertOk()->assertJsonPath('data.last_done_odometer', null);
    ($this->done)($oil, ['odometer' => 10600])->assertOk()->assertJsonPath('data.due_odometer', 15600);
});

it('changes nothing when the same is said twice', function () {
    $repeats = reminderOf($this->workspace, $this->car, ['due_on' => '2027-01-01', 'repeat_months' => 1])->id;
    $first = ($this->done)($repeats)->assertOk()->json('data');
    expect($first)->toMatchArray(['state' => 'coming', 'due_on' => '2027-02-12'])->and(($this->done)($repeats)->assertOk()->json('data'))->toBe($first)
        ->and(logOf($this->workspace, $repeats)->pluck('action')->all())->toBe(['asset_reminder.created', 'asset_reminder.done']);

    $once = reminderOf($this->workspace, $this->car, ['due_on' => '2027-01-01'])->id;
    ($this->done)($once)->assertOk()->assertContract()->assertJsonPath('data.state', 'done')->assertJsonPath('data.can.complete', false);
    ($this->done)($once)->assertApiError(409, 'reminder_is_done')->assertContract();
    ($this->client)()->postJson("{$this->path}/{$once}/snooze", ['until' => '2027-02-01'])->assertApiError(409, 'reminder_is_done')->assertContract();
    // Another day opens it again, and another title does not.
    ($this->client)()->patchJson("{$this->path}/{$once}", ['title' => 'Y'])->assertOk()->assertJsonPath('data.state', 'done');
    ($this->client)()->patchJson("{$this->path}/{$once}", ['due_on' => '2027-02-01'])->assertOk()->assertJsonPath('data.state', 'coming')->assertJsonPath('data.last_done_on', '2027-01-12');
    foreach ([['until' => '2027-01-12'], ['until' => 'x'], []] as $data) {
        ($this->client)()->postJson("{$this->path}/{$once}/snooze", $data)->assertValidationFailed(['until'])->assertContract();
    }
});

it('says that it is due once, and again after it was put off or done', function () {
    ($this->at)(1000);
    $day = reminderOf($this->workspace, $this->car, ['title' => 'day', 'due_on' => '2027-01-14', 'repeat_months' => 1])->id;
    $way = reminderOf($this->workspace, $this->car, ['title' => 'way', 'due_on' => null, 'due_odometer' => 1500])->id;
    expect(($this->announce)())->toBe([]);
    Carbon::setTestNow('2027-01-14 10:00:00');
    expect(($this->announce)())->toBe(['day'])->and(($this->announce)())->toBe([])->and(logOf($this->workspace, $day)->pluck('action')->all())->toBe(['asset_reminder.created', 'asset_reminder.due']);
    ($this->at)(1501, '2027-01-14');
    expect(($this->announce)())->toBe(['way']);

    ($this->client)()->postJson("{$this->path}/{$way}/snooze", ['until' => '2027-01-16'])->assertOk();
    expect(($this->announce)())->toBe([]);
    Carbon::setTestNow('2027-01-16 10:00:00');
    expect(($this->announce)())->toBe(['way'])->and(($this->announce)())->toBe([]);
    ($this->done)($way)->assertOk();
    ($this->done)($day)->assertOk();
    expect(($this->announce)())->toBe([]);
    Carbon::setTestNow('2027-02-20 10:00:00');
    ($this->client)()->patchJson("/api/v1/cost-centers/{$this->car->id}", ['is_archived' => true])->assertOk();
    expect(($this->announce)())->toBe([]);
    ($this->client)()->patchJson("/api/v1/cost-centers/{$this->car->id}", ['is_archived' => false])->assertOk();
    Features::disable($this->workspace, 'cost_centers');
    expect(($this->announce)())->toBe([]);
    Features::enable($this->workspace, 'cost_centers');
    expect(($this->announce)())->toBe(['day']);
});

it('says it again when the odometer that was reached was a mistake', function (string $correction) {
    $typo = ($this->at)(98000);
    $way = reminderOf($this->workspace, $this->car, ['title' => 'way', 'due_on' => null, 'due_odometer' => 9900])->id;
    $both = reminderOf($this->workspace, $this->car, ['title' => 'both', 'due_on' => '2027-01-12', 'due_odometer' => 9900])->id;
    expect(($this->announce)())->toBe(['way', 'both']);
    $correction === 'deleted'
        ? ($this->client)()->deleteJson("/api/v1/cost-centers/{$this->car->id}/logs/{$typo->id}")->assertNoContent()
        : ($this->client)()->patchJson("/api/v1/cost-centers/{$this->car->id}/logs/{$typo->id}", ['odometer' => 9800])->assertOk();
    expect(($this->announce)())->toBe([]);
    ($this->at)(9900);
    // The other one was due by its day all the time.
    expect(($this->announce)())->toBe(['way'])->and(($this->announce)())->toBe([]);
    expect(logOf($this->workspace, $way)->pluck('action')->all())->toBe(['asset_reminder.created', 'asset_reminder.due', 'asset_reminder.due'])->and(logOf($this->workspace, $both))->toHaveCount(2);
})->with(['corrected', 'deleted']);

it('goes on when one of them fails', function () {
    foreach (['first', 'second'] as $title) {
        reminderOf($this->workspace, $this->car, ['title' => $title, 'due_on' => '2027-01-01']);
    }
    Event::listen('eloquent.created: App\Modules\Kernel\Activity\ActivityLog', function ($entry) {
        if ($entry->action === 'asset_reminder.due' && $entry->changes['title'] === 'first' && ! $this->isFixed) {
            throw new RuntimeException('Broken');
        }
    });
    $this->isFixed = false;
    expect(($this->announce)())->toBe(['second']);
    $this->isFixed = true;
    expect(($this->announce)())->toBe(['first']);
});

it('asks in the morning of each timezone', function () {
    Queue::fake();
    $far = Tenants::workspace(attributes: ['timezone' => 'Asia/Tokyo']);
    // Eight in Cairo.
    Carbon::setTestNow('2027-01-13 06:10:00');
    $this->artisan('asset-reminders:announce')->assertSuccessful();
    Queue::assertPushed(AnnounceReminders::class, 1);
    Queue::assertPushed(AnnounceReminders::class, fn (AnnounceReminders $job) => $job->workspaceId === $this->workspace->id);
    $this->artisan('asset-reminders:announce', ['--all' => true])->assertSuccessful();
    Queue::assertPushed(AnnounceReminders::class, fn (AnnounceReminders $job) => $job->workspaceId === $far->id);
});

it('runs as a job', function () {
    reminderOf($this->workspace, $this->car, ['title' => 'late', 'due_on' => '2027-01-01']);
    AnnounceReminders::dispatchSync($this->workspace->id);
    expect($this->raised)->toBe(['late']);
});

it('has at most fifty, and none on an archived one', function () {
    foreach (range(1, 50) as $number) {
        reminderOf($this->workspace, $this->car, ['title' => "R{$number}"]);
    }
    expect(($this->list)())->toHaveCount(50);
    ($this->client)()->postJson($this->path, ['title' => 'X', 'due_on' => '2027-03-10'])->assertApiError(409, 'reminder_limit_reached')->assertContract();
    ($this->client)()->deleteJson("{$this->path}/".($this->list)()[0]['id'])->assertNoContent();
    ($this->client)()->patchJson("/api/v1/cost-centers/{$this->car->id}", ['is_archived' => true])->assertOk();
    ($this->client)()->postJson($this->path, ['title' => 'X', 'due_on' => '2027-03-10'])->assertApiError(409, 'cost_center_is_archived')->assertContract();
});

it('names a shared repeating item, and shows it to who may see it', function () {
    Features::enable($this->workspace, 'scheduled');
    $account = Accounts::make($this->workspace);
    $member = Tenants::member($this->workspace);
    $item = repeatingItem($this->workspace, $account, ['title' => 'Insurance', 'amount' => money(1800000), 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2027-03-01']]);
    $hidden = repeatingItem($this->workspace, Accounts::make($this->workspace, ['visibility' => 'private'], as: $member), ['schedule' => ['frequency' => 'monthly', 'starts_on' => '2027-03-01']], $member);
    $post = fn (string $id, $user = null) => ($this->client)($user)->postJson($this->path, ['title' => 'X', 'due_on' => '2027-03-10', 'scheduled_item_id' => $id]);
    $created = $post(strtoupper($item->id))->assertCreated()->assertContract()->assertJsonPath('data.scheduled_item.id', $item->id)->assertJsonPath('data.scheduled_item.amount', money(1800000));
    // Everybody reads the reminder, so not even its owner can name a private one.
    $post($hidden->id, $member)->assertValidationFailed(['scheduled_item_id']);
    $post($hidden->id)->assertValidationFailed(['scheduled_item_id']);
    Features::disable($this->workspace, 'planning', 'forecast', 'calendar', 'scheduled');
    expect(($this->list)()[0]['scheduled_item'])->toBeNull();
    $post($item->id)->assertValidationFailed(['scheduled_item_id']);
    // What it has it keeps.
    ($this->client)()->patchJson("{$this->path}/{$created->json('data.id')}", ['title' => 'Y', 'scheduled_item_id' => $item->id])->assertOk();
});
