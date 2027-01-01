<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Attachments\Jobs\RemindOfExpiringAttachments;
use App\Modules\Contacts\Actions\CreateDue;
use App\Modules\Contacts\Actions\RecordDuePayment;
use App\Modules\Contacts\Actions\UpdateDue;
use App\Modules\Contacts\Models\Due;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Money\Money;
use App\Modules\Notifications\Jobs\DeliverNotification;
use App\Modules\Notifications\Jobs\SendPush;
use App\Modules\Notifications\Jobs\TellMembers;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Notifications\Models\PushDevice;
use App\Modules\Notifications\Push\PushFailed;
use App\Modules\Scheduled\Actions\SkipOccurrence;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/../../Attachments/Tests/Helpers.php';

beforeEach(function () {
    pushIsSetUp();
    // 8:00 in Cairo.
    Carbon::setTestNow('2027-01-10 06:00:00');
    $this->workspace = Tenants::workspace(attributes: ['type' => 'business', 'persona' => 'business', 'base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($this->workspace, 'scheduled', 'invoicing');
    $this->owner = $this->workspace->owner;
    $this->account = Accounts::make($this->workspace, openingBalance: 10000000);
    $this->due = fn (string $on = '2027-01-11'): Due => Tenants::within($this->workspace, fn () => app(CreateDue::class)->handle([
        ...dueData(contactOf($this->workspace, 'Mona')), 'due_on' => $on, 'amount' => Money::of(150000, 'EGP'),
    ]), as: $this->owner);
    $this->deliverAt = fn (): ?string => Tenants::within($this->workspace, fn () => Notification::query()->sole()->deliver_at?->toIso8601ZuluString());
});

it('waits for the morning, then sends to each device in its language, without an amount', function () {
    [$phone, $tablet] = [phoneOf($this->owner), phoneOf($this->owner, 'ar')];
    $due = ($this->due)();
    remind($this->workspace);
    expect(($this->deliverAt)())->toBe('2027-01-10T07:00:00Z')->and(pushed())->toBe([]);
    // Too early: nothing, whoever runs it.
    deliverWaiting($this->workspace);
    expect(pushed())->toBe([]);

    Carbon::setTestNow('2027-01-10 07:00:00');
    deliverWaiting($this->workspace);
    deliverWaiting($this->workspace);
    $id = Tenants::within($this->workspace, fn () => Notification::query()->sole()->id);
    $data = ['id' => $id, 'workspace_id' => $this->workspace->id, 'kind' => 'due', 'target_id' => $due->id];
    expect(pushed())->toBe([
        ['token' => $phone->address, 'title' => 'Mona owes you, due tomorrow', 'body' => 'Dinner', 'data' => $data],
        ['token' => $tablet->address, 'title' => "لك عند \u{2068}Mona\u{2069}، يستحق غدًا", 'body' => 'Dinner', 'data' => $data],
    ])->and(($this->deliverAt)())->toBeNull()->and($phone->refresh()->last_used_at)->not->toBeNull();
    Http::assertSent(fn ($request) => ! str_contains((string) $request->body(), '1500') && ! str_contains((string) $request->body(), 'EGP'));
});

it('sends only in the day hours of the workspace', function (string $now, string $timezone, string $expected) {
    DB::table('workspaces')->where('id', $this->workspace->id)->update(['timezone' => $timezone]);
    Carbon::setTestNow($now);
    $due = ($this->due)(Carbon::now($timezone)->toDateString());
    tell($this->workspace->refresh(), 'due.soon', $due->id, $due->due_on);
    $sent = $expected === 'now';
    expect(($this->deliverAt)())->toBe($sent ? null : $expected);
})->with([
    'just before nine' => ['2027-01-10 06:59:59', 'Africa/Cairo', '2027-01-10T07:00:00Z'],
    'nine' => ['2027-01-10 07:00:00', 'Africa/Cairo', 'now'],
    'just before nine in the evening' => ['2027-01-10 18:59:59', 'Africa/Cairo', 'now'],
    'nine in the evening' => ['2027-01-10 19:00:00', 'Africa/Cairo', '2027-01-11T07:00:00Z'],
    'just before midnight' => ['2027-01-10 21:59:59', 'Africa/Cairo', '2027-01-11T07:00:00Z'],
    'midnight' => ['2027-01-10 22:00:00', 'Africa/Cairo', '2027-01-11T07:00:00Z'],
    'an offset of half an hour' => ['2027-01-10 03:29:00', 'Asia/Kolkata', '2027-01-10T03:30:00Z'],
    'the night before the clocks go forward' => ['2027-03-13 23:00:00', 'America/New_York', 'now'],
    'the night the clocks go forward' => ['2027-03-14 04:00:00', 'America/New_York', '2027-03-14T13:00:00Z'],
    'far in the east' => ['2027-01-09 21:00:00', 'Pacific/Auckland', 'now'],
]);

it('puts it off again when the queue was behind and it is night', function () {
    phoneOf($this->owner);
    ($this->due)();
    remind($this->workspace);
    Carbon::setTestNow('2027-01-10 20:00:00');
    Queue::fake();
    Tenants::within($this->workspace, fn () => (new DeliverNotification(Notification::query()->sole()->id))->handle());
    expect(($this->deliverAt)())->toBe('2027-01-11T07:00:00Z');
    Queue::assertPushed(DeliverNotification::class, fn ($job) => $job->delay->getTimestamp() === strtotime('2027-01-11 07:00:00 UTC'));
    Queue::assertNotPushed(SendPush::class);

    // A second try for one device that fell into the night.
    $id = Tenants::within($this->workspace, fn () => Notification::query()->sole()->id);
    Tenants::within($this->workspace, fn () => app()->call([new SendPush($id, PushDevice::query()->sole()->id), 'handle']));
    expect(pushed())->toBe([]);
    Queue::assertPushed(SendPush::class, fn ($job) => $job->delay->getTimestamp() === strtotime('2027-01-11 07:00:00 UTC'));
});

it('is not delivered when it is over by then', function (Closure $change, string $type = 'due.soon') {
    phoneOf($this->owner);
    $due = ($this->due)();
    repeatingItem($this->workspace, $this->account, ['posting_mode' => 'confirm', 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2027-01-11']]);
    remind($this->workspace);
    $change->call($this, $due);
    Carbon::setTestNow('2027-01-10 07:00:00');
    deliverWaiting($this->workspace);
    expect(array_column(pushed(), 'title'))->toBe([$type === 'due.soon' ? 'Rent is due tomorrow' : 'Mona owes you, due tomorrow']);
})->with([
    'paid' => fn (Due $due) => Tenants::within($this->workspace, fn () => app(RecordDuePayment::class)->handle($due, ['account_id' => $this->account->id]), as: $this->owner),
    'moved' => fn (Due $due) => Tenants::within($this->workspace, fn () => app(UpdateDue::class)->handle($due, ['due_on' => '2027-02-01']), as: $this->owner),
    'read' => fn (Due $due) => Tenants::within($this->workspace, fn () => Notification::query()->where('type', 'due.soon')->update(['read_at' => now()])),
    'switched off' => fn (Due $due) => setPreference($this->owner, $this->workspace, ['groups' => [['key' => 'dues', 'push' => false]]]),
]);

it('is not delivered when a bill was skipped', function () {
    phoneOf($this->owner);
    $item = repeatingItem($this->workspace, $this->account, ['posting_mode' => 'confirm', 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2027-01-11']]);
    remind($this->workspace);
    $occurrence = occurrenceOf($this->workspace, $item, '2027-01-11');
    Tenants::within($this->workspace, fn () => app(SkipOccurrence::class)->handle($occurrence), as: $this->owner);
    Carbon::setTestNow('2027-01-10 07:00:00');
    deliverWaiting($this->workspace);
    expect(pushed())->toBe([]);
});

it('asks for the right of the moment it sends', function (Closure $lose) {
    $member = Tenants::member($this->workspace, Role::ADMIN);
    phoneOf($member);
    $account = Accounts::make($this->workspace, ['visibility' => 'workspace'], 1000000);
    repeatingItem($this->workspace, $account, ['posting_mode' => 'confirm', 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2027-01-11']]);
    remind($this->workspace);
    expect(toldTo($this->workspace, $member))->toBe(['scheduled.soon']);
    $lose->call($this, $member, $account);
    Carbon::setTestNow('2027-01-10 07:00:00');
    deliverWaiting($this->workspace);
    expect(pushed())->toBe([]);
})->with([
    'the account became private' => fn ($member, $account) => Tenants::as($this, $this->owner, $this->workspace)->patchJson("/api/v1/accounts/{$account->id}", ['visibility' => 'private'])->assertOk(),
    'another role' => fn ($member) => Tenants::within($this->workspace, fn () => WorkspaceMember::query()->where('user_id', $member->id)->update(['role_id' => Role::system(Role::VIEWER)->id])),
    'left' => fn ($member) => Tenants::within($this->workspace, fn () => WorkspaceMember::query()->where('user_id', $member->id)->delete()),
    'suspended by an admin' => fn ($member) => $member->delete(),
    'the module is off' => fn () => Features::disable($this->workspace, 'calendar', 'planning', 'forecast', 'scheduled'),
]);

it('ends with the session or the token', function (Closure $end) {
    $phone = phoneOf($this->owner);
    $end->call($this, $phone);
    Carbon::setTestNow('2027-01-10 07:00:00');
    $due = ($this->due)();
    tell($this->workspace, 'due.soon', $due->id, $due->due_on);
    expect(pushed())->toBe([]);
    $this->artisan('notifications:run')->assertSuccessful();
    expect(PushDevice::query()->count())->toBe(0);
})->with([
    'revoked' => fn (PushDevice $phone) => Tenants::as($this, $this->owner, $this->workspace)->deleteJson("/api/v1/me/devices/{$phone->user_device_id}")->assertNoContent(),
    'its token is gone' => fn (PushDevice $phone) => $this->owner->tokens()->delete(),
]);

it('forgets an address that is gone, and tries again after any other trouble', function () {
    pushIsSetUp(['fcm.googleapis.com/v1/*' => Http::sequence()
        ->push(['error' => ['status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]], 404)
        ->push(['error' => ['status' => 'NOT_FOUND']], 404)
        ->push('down', 503)
        ->push(['name' => 'ok'])]);
    Queue::fake();
    Carbon::setTestNow('2027-01-10 07:00:00');
    $due = ($this->due)();
    tell($this->workspace, 'due.soon', $due->id, $due->due_on);
    $id = Tenants::within($this->workspace, fn () => Notification::query()->sole()->id);
    $send = fn (PushDevice $device) => Tenants::within($this->workspace, fn () => app()->call([new SendPush($id, $device->id), 'handle']));

    $send($gone = phoneOf($this->owner));
    expect(PushDevice::query()->find($gone->id))->toBeNull();
    $phone = phoneOf($this->owner);
    foreach ([404, 503] as $status) {
        // No address and no text in it: it ends in the log.
        expect(fn () => $send($phone))->toThrow(fn (PushFailed $e) => expect($e->getMessage())->toBe("Firebase answered {$status}.")->and($e->getPrevious())->toBeNull());
    }
    expect($phone->refresh()->last_used_at)->toBeNull();
    $send($phone);
    expect($phone->refresh()->last_used_at)->not->toBeNull();
});

it('keeps no text and no address in the queue or the log', function () {
    Queue::fake();
    Log::spy();
    $phone = phoneOf($this->owner);
    Carbon::setTestNow('2027-01-10 07:00:00');
    $due = ($this->due)();
    tell($this->workspace, 'due.soon', $due->id, $due->due_on);
    Tenants::within($this->workspace, fn () => (new DeliverNotification(Notification::query()->sole()->id))->handle());
    Queue::assertPushed(SendPush::class, fn (SendPush $job) => ! str_contains(serialize($job), $phone->address) && ! str_contains(serialize($job), 'Mona'));
    Log::shouldNotHaveReceived('info');
});

it('tells who sees the record that a paper ends soon', function () {
    setUpAttachments();
    Features::enable($this->workspace, 'fx_records');
    $member = Tenants::member($this->workspace, Role::VIEWER);
    $shared = recordOf($this->workspace);
    upload($this->owner, $this->workspace, $shared, ['kind' => 'warranty', 'expires_on' => '2027-01-24', 'file' => pdfFile('fridge.pdf')])->assertCreated();
    upload($this->owner, $this->workspace, recordOf($this->workspace, private: true), ['kind' => 'contract', 'expires_on' => '2027-01-24'])->assertCreated();
    $phone = phoneOf($member);
    RemindOfExpiringAttachments::dispatch($this->workspace->id);
    RemindOfExpiringAttachments::dispatch($this->workspace->id);
    expect(toldTo($this->workspace, $this->owner))->toBe(['attachment.expiring', 'attachment.expiring'])->and(toldTo($this->workspace, $member))->toBe(['attachment.expiring'])->and(pushed())->toBe([]);
    Carbon::setTestNow('2027-01-10 07:00:00');
    deliverWaiting($this->workspace);
    expect(pushed())->toHaveCount(1)
        ->and(pushed()[0])->toMatchArray(['token' => $phone->address, 'title' => 'A warranty ends in 14 days', 'body' => 'fridge.pdf, January 24'])
        ->and(listFor($member, $this->workspace, 'ar')[0])->toMatchArray(['title' => 'ضمان ينتهي بعد 14 يومًا', 'body' => "\u{2068}fridge.pdf\u{2069}، 24 يناير", 'target' => ['kind' => 'fx_record', 'id' => $shared->id], 'amount' => null]);
});

it('takes the mark of a paper back when telling fails, and sends nothing', function () {
    setUpAttachments();
    Features::enable($this->workspace, 'fx_records');
    $members = [$this->owner, Tenants::member($this->workspace, Role::ADMIN)];
    array_map(phoneOf(...), $members);
    Carbon::setTestNow('2027-01-10 07:00:00');
    upload($this->owner, $this->workspace, recordOf($this->workspace), ['kind' => 'warranty', 'expires_on' => '2027-01-24'])->assertCreated();
    Exceptions::fake();
    // The second member's row cannot be written: the first one's must not stay.
    DB::statement("alter table notifications add constraint only_the_owner check (user_id = '{$this->owner->id}')");
    RemindOfExpiringAttachments::dispatch($this->workspace->id);
    expect(toldTo($this->workspace, $this->owner))->toBe([])->and(pushed())->toBe([]);
    Exceptions::assertReportedCount(1);

    DB::statement('alter table notifications drop constraint only_the_owner');
    Carbon::setTestNow('2027-01-11 07:00:00');
    RemindOfExpiringAttachments::dispatch($this->workspace->id);
    foreach ($members as $member) {
        expect(toldTo($this->workspace, $member))->toBe(['attachment.expiring']);
    }
    expect(pushed())->toHaveCount(2);
});

it('never costs somebody their payment when telling fails', function () {
    DB::statement('alter table notifications add constraint nobody check (false)');
    Queue::fake();
    $invoice = invoiceOf($this->workspace, ['contact_id' => contactOf($this->workspace, 'Nile', ['is_client' => true])->id, 'due_on' => '2027-01-20'], 1000, true);
    Tenants::as($this, $this->owner, $this->workspace)->withHeader('Idempotency-Key', 'pay-2')->postJson("/api/v1/invoices/{$invoice->id}/pay", ['account_id' => $this->account->id])->assertSuccessful();
    Queue::assertPushed(TellMembers::class);
});
