<?php

require_once __DIR__.'/Helpers.php';

use App\Modules\Attachments\Events\AttachmentExpiring;
use App\Modules\Attachments\Jobs\RemindOfExpiringAttachments;
use App\Modules\Attachments\Models\Attachment;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    setUpAttachments();
    Event::fake([AttachmentExpiring::class]);
});

it('raises one event per file, two weeks ahead', function () {
    Carbon::setTestNow('2027-01-15 10:00:00');
    $workspace = workspaceWithRecords();
    $record = recordOf($workspace);
    $add = fn (?string $on) => upload($workspace->owner, $workspace, $record, ['kind' => 'warranty', 'expires_on' => $on])->json('data.id');
    $due = $add('2027-01-29');
    $near = $add('2027-01-16');
    $later = $add('2027-01-30');
    $add('2027-01-14');
    $add(null);

    RemindOfExpiringAttachments::dispatch($workspace->id);
    RemindOfExpiringAttachments::dispatch($workspace->id);

    Event::assertDispatchedTimes(AttachmentExpiring::class, 2);
    Event::assertDispatched(fn (AttachmentExpiring $event) => $event->attachmentId === $due && $event->expiresOn === '2027-01-29'
        && $event->workspaceId === $workspace->id && $event->attachableType === 'fx_record' && $event->attachableId === $record->id);
    Event::assertDispatched(fn (AttachmentExpiring $event) => $event->attachmentId === $near);
    expect(Tenants::within($workspace, fn () => ActivityLog::query()->where('action', 'attachment.expiry_reminded')->count()))->toBe(2);

    // The next day the third one comes near, and a changed date counts as a new one.
    Carbon::setTestNow('2027-01-16 10:00:00');
    Tenants::within($workspace, fn () => Attachment::query()->findOrFail($due)->update(['expires_on' => '2027-01-20']));
    RemindOfExpiringAttachments::dispatch($workspace->id);
    Event::assertDispatchedTimes(AttachmentExpiring::class, 4);
    Event::assertDispatched(fn (AttachmentExpiring $event) => $event->attachmentId === $later);
    Event::assertDispatched(fn (AttachmentExpiring $event) => $event->attachmentId === $due && $event->expiresOn === '2027-01-20');
});

it('keeps the reminder for the next morning when a listener fails, and goes on with the other files', function () {
    Carbon::setTestNow('2027-01-15 10:00:00');
    $workspace = workspaceWithRecords();
    $record = recordOf($workspace);
    $ids = array_map(fn () => upload($workspace->owner, $workspace, $record, ['expires_on' => '2027-01-20'])->json('data.id'), range(1, 3));
    Event::getFacadeRoot()->except([AttachmentExpiring::class]);
    Exceptions::fake();
    $fails = true;
    $told = [];
    Event::listen(AttachmentExpiring::class, function (AttachmentExpiring $event) use (&$fails, &$told, $ids) {
        // Within the transaction of the mark: what the listener stores goes with it. (The test itself is one level.)
        expect(DB::transactionLevel())->toBeGreaterThan(1);
        if ($fails && $event->attachmentId === $ids[1]) {
            DB::select('select * from a_table_that_is_not_there');
        }
        $told[] = $event->attachmentId;
    });
    $marked = fn (): array => Tenants::within($workspace, fn () => Attachment::query()->whereNotNull('reminded_for')->orderBy('id')->pluck('id')->all());

    RemindOfExpiringAttachments::dispatch($workspace->id);
    expect($told)->toBe([$ids[0], $ids[2]])->and($marked())->toBe([$ids[0], $ids[2]])
        ->and(Tenants::within($workspace, fn () => ActivityLog::query()->where('action', 'attachment.expiry_reminded')->count()))->toBe(2);
    Exceptions::assertReportedCount(1);

    $fails = false;
    Carbon::setTestNow('2027-01-16 10:00:00');
    RemindOfExpiringAttachments::dispatch($workspace->id);
    expect($told)->toBe([$ids[0], $ids[2], $ids[1]])->and($marked())->toBe($ids);
});

it('counts the days by the calendar of the workspace', function () {
    // 22:30 UTC is already the 16th in Cairo.
    Carbon::setTestNow('2027-01-15 22:30:00');
    $cairo = workspaceWithRecords(['timezone' => 'Africa/Cairo']);
    $newYork = workspaceWithRecords(['timezone' => 'America/New_York']);
    foreach ([$cairo, $newYork] as $workspace) {
        upload($workspace->owner, $workspace, recordOf($workspace), ['expires_on' => '2027-01-30'])->assertCreated();
        RemindOfExpiringAttachments::dispatch($workspace->id);
    }

    Event::assertDispatchedTimes(AttachmentExpiring::class, 1);
    Event::assertDispatched(fn (AttachmentExpiring $event) => $event->workspaceId === $cairo->id);
});

it('says nothing about records in the bin or of a module that is off, and catches up when they are back', function () {
    $workspace = workspaceWithRecords();
    $record = recordOf($workspace);
    upload($workspace->owner, $workspace, $record, ['expires_on' => now()->addDays(3)->toDateString()])->assertCreated();

    Tenants::within($workspace, fn () => $record->delete());
    RemindOfExpiringAttachments::dispatch($workspace->id);
    Tenants::within($workspace, fn () => $record->restore());
    Features::disable($workspace, 'fx_records');
    RemindOfExpiringAttachments::dispatch($workspace->id);
    Event::assertNotDispatched(AttachmentExpiring::class);

    Features::enable($workspace, 'fx_records');
    RemindOfExpiringAttachments::dispatch($workspace->id);
    Event::assertDispatchedTimes(AttachmentExpiring::class, 1);
});

it('logs the reminder about a private record for its owner only, and leaves no workspace bound', function () {
    $workspace = workspaceWithRecords();
    $member = Tenants::member($workspace);
    upload($member, $workspace, recordOf($workspace, $member, private: true), ['expires_on' => now()->addDays(3)->toDateString()])->assertCreated();

    RemindOfExpiringAttachments::dispatch($workspace->id);

    expect(app(WorkspaceContext::class)->isBound())->toBeFalse()
        ->and(Tenants::within($workspace, fn () => ActivityLog::query()->where('action', 'attachment.expiry_reminded')->sole()->private_to))->toBe($member->id);
});

it('queues each workspace in its own morning', function () {
    Queue::fake();
    Carbon::setTestNow('2027-01-15 06:00:00');
    $cairo = Tenants::workspace(null, ['timezone' => 'Africa/Cairo']);
    $newYork = Tenants::workspace(null, ['timezone' => 'America/New_York']);
    Tenants::workspace(null, ['timezone' => 'Africa/Cairo'])->delete();

    $this->artisan('attachments:remind-expiring')->assertSuccessful();
    Queue::assertPushedTimes(RemindOfExpiringAttachments::class, 1);
    Queue::assertPushed(fn (RemindOfExpiringAttachments $job) => $job->workspaceId === $cairo->id);

    Carbon::setTestNow('2027-01-15 13:00:00');
    $this->artisan('attachments:remind-expiring')->assertSuccessful();
    Queue::assertPushed(fn (RemindOfExpiringAttachments $job) => $job->workspaceId === $newYork->id);

});

it('runs every hour once somebody listens, and not before', function () {
    $scheduled = function (): ?string {
        app()->forgetInstance(Schedule::class);

        return collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'attachments:remind-expiring'))?->expression;
    };

    // It marks every file it raised, so running without a listener would lose the reminder for good.
    expect($scheduled())->toBeNull();
    Event::listen(AttachmentExpiring::class, fn () => null);
    expect($scheduled())->toBe('0 * * * *');
});
