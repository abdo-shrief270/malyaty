<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Contacts\Actions\CreateDue;
use App\Modules\Contacts\Actions\UpdateDue;
use App\Modules\Contacts\Models\Due;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Money\Money;
use App\Modules\Notifications\Jobs\MakeWorkspaceReminders;
use App\Modules\Notifications\Jobs\QueueWorkspaceMails;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Notifications\Support\Name;
use App\Modules\Scheduled\Actions\ProcessDueOccurrences;
use App\Modules\Scheduled\Actions\SkipOccurrence;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    pushIsSetUp();
    // 8:00 in Cairo, which is two hours ahead in winter.
    Carbon::setTestNow('2027-01-10 06:00:00');
    $this->workspace = Tenants::workspace(attributes: ['type' => 'business', 'persona' => 'business', 'base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($this->workspace, 'scheduled', 'invoicing');
    $this->owner = $this->workspace->owner;
    $this->account = Accounts::make($this->workspace, ['name' => 'Main bank account'], 10000000);
    $this->due = fn (?string $on, array $data = []): Due => Tenants::within($this->workspace, fn () => app(CreateDue::class)->handle([
        ...dueData(contactOf($this->workspace, 'Mona')), 'due_on' => $on, 'title' => 'Dinner', ...$data, 'amount' => Money::of(150000, 'EGP'),
    ]), as: $this->owner);
    $this->item = fn (string $on, array $data = [], ?string $mode = 'confirm') => repeatingItem($this->workspace, $data['account'] ?? $this->account,
        ['posting_mode' => $mode, 'schedule' => ['frequency' => 'monthly', 'starts_on' => $on], ...array_diff_key($data, ['account' => 0])]);
    $this->day = fn () => Tenants::within($this->workspace, fn () => app(ProcessDueOccurrences::class)->handle());
});

it('tells about a bill as many days before as the member chose, and once', function () {
    $member = Tenants::member($this->workspace, Role::ADMIN);
    setPreference($member, $this->workspace, ['days_before' => 3]);
    ($this->item)('2027-01-13');
    // Money that comes is no bill.
    ($this->item)('2027-01-13', ['kind' => 'salary', 'title' => 'Salary']);

    remind($this->workspace);
    expect(toldTo($this->workspace, $this->owner))->toBe([])->and(toldTo($this->workspace, $member))->toBe(['scheduled.soon']);
    Carbon::setTestNow('2027-01-12 06:00:00');
    remind($this->workspace);
    remind($this->workspace);
    expect(toldTo($this->workspace, $this->owner))->toBe(['scheduled.soon'])->and(toldTo($this->workspace, $member))->toBe(['scheduled.soon']);

    $row = listFor($this->owner, $this->workspace)[0];
    expect($row)->toMatchArray(['title' => 'Rent is due tomorrow', 'body' => 'You will be asked about it that day', 'icon' => 'calendar-clock', 'tone' => 'neutral', 'amount' => ['amount' => 500000, 'currency' => 'EGP']])
        ->and($row['target']['kind'])->toBe('scheduled_item')
        ->and(listFor($this->owner, $this->workspace, 'ar')[0]['title'])->toBe("\u{2068}Rent\u{2069} مستحق غدًا");
});

it('tells when something waits for an answer, and not what the app records by itself', function () {
    ($this->item)('2027-01-10');
    ($this->item)('2027-01-10', ['kind' => 'salary', 'title' => 'Salary'], 'auto');
    ($this->day)();
    ($this->day)();

    expect(toldTo($this->workspace, $this->owner))->toBe(['scheduled.due', 'scheduled.posted']);
    [$salary, $rent] = listFor($this->owner, $this->workspace);
    if ($salary['type'] !== 'scheduled.posted') {
        [$salary, $rent] = [$rent, $salary];
    }
    expect($rent)->toMatchArray(['title' => 'Rent is due today', 'body' => 'Tap when you have paid it'])
        ->and($salary)->toMatchArray(['title' => 'Salary was recorded', 'body' => 'Into Main bank account', 'tone' => 'positive'])
        // What was recorded by itself is only in the app, unless somebody asks for more.
        ->and(Tenants::within($this->workspace, fn () => Notification::query()->whereNotNull('deliver_at')->pluck('type')->all()))->toBe(['scheduled.due']);
});

it('says why something could not be recorded', function () {
    $dollars = Accounts::make($this->workspace, ['name' => 'Dollars', 'currency' => 'USD']);
    ($this->item)('2027-01-10', ['account' => $dollars, 'title' => 'Hosting', 'amount' => ['amount' => 1000, 'currency' => 'USD']], 'auto');
    Carbon::setTestNow('2027-01-10 06:00:00');
    ($this->day)();
    Carbon::setTestNow('2027-01-11 06:00:00');
    ($this->day)();

    expect(toldTo($this->workspace, $this->owner))->toBe(['scheduled.due'])
        ->and(listFor($this->owner, $this->workspace)[0])->toMatchArray(['title' => 'Hosting could not be recorded', 'body' => 'There is no exchange rate for that day.', 'tone' => 'attention']);
});

it('tells about money owed in both directions, before and after the day, once each', function () {
    $receivable = ($this->due)('2027-01-11');
    ($this->due)('2027-01-09', ['direction' => 'payable', 'kind' => 'loan']);
    ($this->due)(null);
    remind($this->workspace);
    remind($this->workspace);
    expect(toldTo($this->workspace, $this->owner))->toBe(['due.late', 'due.soon']);
    $rows = collect(listFor($this->owner, $this->workspace))->keyBy('type');
    expect($rows['due.soon'])->toMatchArray(['title' => 'Mona owes you, due tomorrow', 'body' => 'Dinner', 'tone' => 'neutral', 'target' => ['kind' => 'due', 'id' => $receivable->id]])
        ->and($rows['due.late'])->toMatchArray(['title' => 'You owe Mona, was due yesterday', 'tone' => 'attention']);

    Carbon::setTestNow('2027-01-12 06:00:00');
    remind($this->workspace);
    Carbon::setTestNow('2027-01-13 06:00:00');
    remind($this->workspace);
    expect(toldTo($this->workspace, $this->owner))->toBe(['due.late', 'due.soon', 'due.late']);

    // Another day is another thing to know.
    Tenants::within($this->workspace, fn () => app(UpdateDue::class)->handle(Due::query()->findOrFail($receivable->id), ['due_on' => '2027-01-14']), as: $this->owner);
    remind($this->workspace);
    expect(toldTo($this->workspace, $this->owner))->toBe(['due.late', 'due.soon', 'due.late', 'due.soon']);
});

it('keeps a name of the other script from turning the sentence around', function () {
    ($this->due)('2027-01-11', ['contact_id' => contactOf($this->workspace, 'أحمد علي')->id]);
    remind($this->workspace);
    $title = fn (string $language): string => listFor($this->owner, $this->workspace, $language)[0]['title'];
    expect($title('en'))->toBe("\u{2068}أحمد علي\u{2069} owes you, due tomorrow")->and($title('ar'))->toBe('لك عند أحمد علي، يستحق غدًا');

    $in = function (string $language, string $name): string {
        app()->setLocale($language);

        return Name::in($name);
    };
    expect($in('en', 'Nile Studio, 2'))->toBe('Nile Studio, 2')->and($in('en', 'Rent (إيجار)'))->toBe("\u{2068}Rent (إيجار)\u{2069}")
        ->and($in('ar', 'شقة 12'))->toBe('شقة 12')->and($in('ar', 'Internet'))->toBe("\u{2068}Internet\u{2069}")->and($in('ar', 'ضمان.png'))->toBe("\u{2068}ضمان.png\u{2069}");
});

it('tells about a late invoice once and never about its due', function () {
    $invoice = invoiceOf($this->workspace, ['contact_id' => contactOf($this->workspace, 'Nile Studio', ['is_client' => true])->id, 'due_on' => '2027-01-11'], 1200000, true);
    remind($this->workspace);
    expect(toldTo($this->workspace, $this->owner))->toBe([]);
    foreach (['2027-01-12', '2027-01-13'] as $day) {
        Carbon::setTestNow("{$day} 06:00:00");
        remind($this->workspace);
    }
    expect(toldTo($this->workspace, $this->owner))->toBe(['invoice.late'])
        ->and(listFor($this->owner, $this->workspace)[0])->toMatchArray(['title' => "Invoice {$invoice->number} is late", 'body' => 'Nile Studio, was due yesterday', 'icon' => 'file-text', 'tone' => 'attention',
            'amount' => ['amount' => 1200000, 'currency' => 'EGP'], 'target' => ['kind' => 'invoice', 'id' => $invoice->id]]);
});

it('tells the others that an invoice is paid, and not who recorded it', function () {
    $accountant = Tenants::member($this->workspace, Role::ADMIN);
    $viewer = Tenants::member($this->workspace, Role::VIEWER);
    $invoice = invoiceOf($this->workspace, ['contact_id' => contactOf($this->workspace, 'Nile Studio', ['is_client' => true])->id, 'due_on' => '2027-01-20'], 1200000, true);
    Tenants::as($this, $accountant, $this->workspace)->withHeader('Idempotency-Key', 'pay-1')->postJson("/api/v1/invoices/{$invoice->id}/pay", ['account_id' => $this->account->id])->assertSuccessful();

    expect(toldTo($this->workspace, $this->owner))->toBe(['invoice.paid'])->and(toldTo($this->workspace, $accountant))->toBe([])->and(toldTo($this->workspace, $viewer))->toBe([]);
    $row = listFor($this->owner, $this->workspace)[0];
    expect($row)->toMatchArray(['title' => "Invoice {$invoice->number} was paid", 'body' => 'Nile Studio', 'tone' => 'positive'])
        ->and(json_encode($row))->not->toContain($accountant->name)->not->toContain($accountant->id);
});

it('does not bring up old things when it starts', function () {
    Carbon::setTestNow('2026-12-01 06:00:00');
    ($this->due)('2026-12-20');
    ($this->due)('2027-01-06');
    ($this->due)('2027-01-07');
    ($this->item)('2026-12-10', ['schedule' => ['frequency' => 'custom', 'starts_on' => '2026-12-10', 'total_occurrences' => 1]]);
    Carbon::setTestNow('2027-01-10 06:00:00');
    ($this->day)();
    remind($this->workspace);

    expect(toldTo($this->workspace, $this->owner))->toBe(['due.late'])->and(listFor($this->owner, $this->workspace)[0]['title'])->toBe('Mona owes you, was due 3 days ago');
});

it('tells only who may act on it, and nobody while the module is off or after they left', function () {
    $viewer = Tenants::member($this->workspace, Role::VIEWER);
    $member = Tenants::member($this->workspace, Role::MEMBER);
    $left = Tenants::member($this->workspace, Role::ADMIN);
    $gone = Tenants::member($this->workspace, Role::ADMIN);
    Tenants::within($this->workspace, fn () => WorkspaceMember::query()->where('user_id', $left->id)->update(['status' => WorkspaceMember::SUSPENDED]));
    $gone->delete();
    ($this->item)('2027-01-11');
    ($this->due)('2027-01-11');
    Features::disable($this->workspace, 'calendar', 'planning', 'forecast', 'scheduled');
    remind($this->workspace);
    expect(toldTo($this->workspace, $this->owner))->toBe(['due.soon']);
    Features::enable($this->workspace, 'scheduled');
    remind($this->workspace);

    expect(toldTo($this->workspace, $this->owner))->toBe(['due.soon', 'scheduled.soon']);
    // A member changes only what they made themselves.
    foreach ([$viewer, $member, $left, $gone] as $user) {
        expect(toldTo($this->workspace, $user))->toBe([]);
    }
});

it('tells about a private item only its owner', function () {
    $member = Tenants::member($this->workspace, Role::ADMIN);
    $private = Accounts::make($this->workspace, ['name' => 'Secret', 'visibility' => 'private'], 1000000, as: $member);
    repeatingItem($this->workspace, $private, ['title' => 'Gift', 'posting_mode' => 'confirm', 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2027-01-11']], by: $member);
    remind($this->workspace);
    Carbon::setTestNow('2027-01-11 06:00:00');
    ($this->day)();

    expect(toldTo($this->workspace, $member))->toBe(['scheduled.soon', 'scheduled.due'])->and(toldTo($this->workspace, $this->owner))->toBe([]);
});

it('says nothing any more about what the reader lost sight of', function () {
    $member = Tenants::member($this->workspace, Role::ADMIN);
    $account = Accounts::make($this->workspace, ['name' => 'Joint', 'visibility' => 'workspace'], 1000000, as: $member);
    $item = repeatingItem($this->workspace, $account, ['title' => 'Gift for Omar', 'posting_mode' => 'confirm', 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2027-01-11']], by: $member);
    remind($this->workspace);
    expect(listFor($this->owner, $this->workspace)[0]['title'])->toBe('Gift for Omar is due tomorrow');

    Tenants::as($this, $member, $this->workspace)->patchJson("/api/v1/accounts/{$account->id}", ['visibility' => 'private'])->assertOk();
    foreach (['en' => 'This is not available any more', 'ar' => 'هذا لم يعد متاحًا'] as $language => $title) {
        expect(array_diff_key(listFor($this->owner, $this->workspace, $language)[0], ['id' => 0, 'created_at' => 0]))
            ->toBe(['type' => 'scheduled.soon', 'icon' => 'bell', 'tone' => 'neutral', 'title' => $title, 'body' => null, 'amount' => null, 'target' => null, 'is_available' => false, 'read_at' => null]);
    }
    expect(listFor($member, $this->workspace)[0]['title'])->toBe('Gift for Omar is due tomorrow');

    // The same with a role that lost the right, and a module that is off.
    Features::disable($this->workspace, 'calendar', 'planning', 'forecast', 'scheduled');
    expect(listFor($member, $this->workspace)[0]['is_available'])->toBeFalse();
});

it('stores ids and days only', function () {
    ($this->item)('2027-01-11');
    ($this->due)('2027-01-11');
    remind($this->workspace);
    $rows = Tenants::within($this->workspace, fn () => DB::table('notifications')->get());
    expect($rows)->toHaveCount(2)->and(json_encode($rows))->not->toContain('Rent')->not->toContain('Mona')->not->toContain('Dinner')->not->toContain('150000')
        ->and($rows->pluck('data')->unique()->all())->toBe(['{"on": "2027-01-11"}']);
});

it('deletes what is older than 90 days', function () {
    ($this->due)('2027-01-11');
    remind($this->workspace);
    Carbon::setTestNow('2027-04-10 05:59:00');
    remind($this->workspace);
    expect(toldTo($this->workspace, $this->owner))->toBe(['due.soon']);
    Carbon::setTestNow('2027-04-10 06:01:00');
    remind($this->workspace);
    expect(toldTo($this->workspace, $this->owner))->toBe([]);
});

it('runs for each workspace in its own morning', function () {
    Queue::fake();
    $tokyo = Tenants::workspace(attributes: ['timezone' => 'Asia/Tokyo']);
    $kolkata = Tenants::workspace(attributes: ['timezone' => 'Asia/Kolkata']);
    $this->artisan('notifications:run')->assertSuccessful();
    Queue::assertPushedTimes(MakeWorkspaceReminders::class, 1);
    Queue::assertPushed(MakeWorkspaceReminders::class, fn ($job) => $job->workspaceId === $this->workspace->id);

    // 8:30 there, and it is still the 10th in Tokyo's 24 hours before.
    Carbon::setTestNow('2027-01-10 03:00:00');
    $this->artisan('notifications:run')->assertSuccessful();
    Queue::assertPushed(MakeWorkspaceReminders::class, fn ($job) => $job->workspaceId === $kolkata->id);
    Carbon::setTestNow('2027-01-10 23:00:00');
    $this->artisan('notifications:run')->assertSuccessful();
    Queue::assertPushed(MakeWorkspaceReminders::class, fn ($job) => $job->workspaceId === $tokyo->id);
});

it('catches up in the next two hours when a run was missed', function () {
    Queue::fake();
    setPreference($this->owner, $this->workspace, ['digests' => ['weekly' => true]]);
    $queued = [];
    foreach (range(5, 11) as $hour) {
        Carbon::setTestNow(Carbon::parse('2027-01-10 00:00:00', 'Africa/Cairo')->setHour($hour + 2)->utc());
        $before = [Queue::pushed(MakeWorkspaceReminders::class)->count(), Queue::pushed(QueueWorkspaceMails::class)->count()];
        $this->artisan('notifications:run')->assertSuccessful();
        $queued[$hour + 2] = [Queue::pushed(MakeWorkspaceReminders::class)->count() - $before[0], Queue::pushed(QueueWorkspaceMails::class)->count() - $before[1]];
    }
    expect($queued)->toBe([7 => [0, 0], 8 => [1, 0], 9 => [1, 1], 10 => [1, 1], 11 => [0, 1], 12 => [0, 0], 13 => [0, 0]]);

    // A run that died holds up the next one for half an hour and not for a day.
    $event = collect(app(Schedule::class)->events())->sole(fn ($event) => str_contains((string) $event->command, 'notifications:run'));
    expect($event->withoutOverlapping)->toBeTrue()->and($event->expiresAt)->toBe(30);
});

it('queues emails only where somebody wants some', function () {
    Queue::fake();
    $other = Tenants::workspace(attributes: ['timezone' => 'Africa/Cairo']);
    $off = Tenants::workspace(attributes: ['timezone' => 'Africa/Cairo']);
    setPreference($off->owner, $off, ['digests' => ['weekly' => true]]);
    setPreference($off->owner, $off, ['digests' => ['weekly' => false], 'groups' => [['key' => 'dues', 'push' => false]], 'days_before' => 2]);
    setPreference(Tenants::member($this->workspace, Role::ADMIN), $this->workspace, ['groups' => [['key' => 'dues', 'email' => true]]]);
    Carbon::setTestNow('2027-01-10 07:00:00');
    $this->artisan('notifications:run')->assertSuccessful();
    expect(Queue::pushed(QueueWorkspaceMails::class)->pluck('workspaceId')->all())->toBe([$this->workspace->id])
        ->and(Queue::pushed(MakeWorkspaceReminders::class)->pluck('workspaceId')->all())->toContain($other->id, $off->id);
});

it('counts days by the calendar of the workspace', function () {
    // 23:30 on the 10th in London is the 11th in Cairo.
    Carbon::setTestNow('2027-01-10 23:30:00');
    ($this->due)('2027-01-11');
    remind($this->workspace);
    expect(listFor($this->owner, $this->workspace)[0]['title'])->toBe('Mona owes you, due today');
});

it('drops a skipped one from the list of what may be done, and keeps its text', function () {
    $item = ($this->item)('2027-01-10');
    ($this->day)();
    $occurrence = occurrenceOf($this->workspace, $item, '2027-01-10');
    Tenants::within($this->workspace, fn () => app(SkipOccurrence::class)->handle($occurrence), as: $this->owner);
    expect(listFor($this->owner, $this->workspace)[0])->toMatchArray(['title' => 'Rent is due today', 'is_available' => true]);
});
