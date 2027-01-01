<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Auth\Models\User;
use App\Modules\Categories\Models\Category;
use App\Modules\Contacts\Actions\CreateDue;
use App\Modules\Contacts\Actions\RecordDuePayment;
use App\Modules\Contacts\Models\Due;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Money\Money;
use App\Modules\Notifications\Actions\QueueMorningMails;
use App\Modules\Notifications\Jobs\SendSummary;
use App\Modules\Notifications\Mail\SummaryMail;
use App\Modules\Notifications\Models\NotificationPreference;
use App\Modules\Notifications\Support\Preferences;
use App\Modules\Notifications\Support\StopLink;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Mailer\Exception\TransportException;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    pushIsSetUp();
    // A Sunday, 8:00 in Cairo.
    Carbon::setTestNow('2027-01-10 06:00:00');
    $this->workspace = Tenants::workspace(User::factory()->create(['name' => 'Omar', 'locale' => 'en']), ['name' => 'Studio', 'type' => 'business', 'persona' => 'business', 'base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($this->workspace, 'scheduled', 'invoicing');
    $this->owner = $this->workspace->owner;
    $this->account = Accounts::make($this->workspace, ['opening_on' => '2026-01-01'], 100000000);
    $this->due = fn (string $on, string $name = 'Mona', array $data = []): Due => Tenants::within($this->workspace, fn () => app(CreateDue::class)->handle([
        ...dueData(contactOf($this->workspace, $name)), 'due_on' => $on, ...$data, 'amount' => Money::of(150050, 'EGP'),
    ]), as: $this->owner);
    $this->morning = function (string $at): void {
        Carbon::setTestNow($at);
        Tenants::within($this->workspace, fn () => app(QueueMorningMails::class)->handle());
    };
});

it('collects a morning in one email, and sends none before somebody asks', function () {
    Mail::fake();
    ($this->due)('2027-01-10');
    ($this->due)('2027-01-11', 'Nile Studio');
    remind($this->workspace);
    ($this->morning)('2027-01-10 07:00:00');
    Mail::assertNothingSent();

    setPreference($this->owner, $this->workspace, ['groups' => [['key' => 'dues', 'email' => true]]]);
    ($this->morning)('2027-01-10 07:00:00');
    ($this->morning)('2027-01-10 07:30:00');
    Mail::assertSentCount(1);
    Mail::assertSent(SummaryMail::class, function (SummaryMail $mail) {
        $mail->assertTo($this->owner->email);
        $mail->assertHasSubject('Your notifications, Omar');
        $mail->assertSeeInOrderInHtml(['Studio', 'Mona owes you, due today', 'EGP 1,500.50', 'Nile Studio owes you, due tomorrow', 'Open the app', 'Stop it']);

        return true;
    });
    // The next morning there is nothing new.
    ($this->morning)('2027-01-11 07:00:00');
    Mail::assertSentCount(1);
});

it('lets a sentence go the way of its language, whatever the script of the name it begins with', function (string $language, string $sentence, string $way) {
    Mail::fake();
    $this->owner->update(['locale' => $language]);
    repeatingItem($this->workspace, $this->account, ['title' => $language === 'ar' ? 'Internet' : 'الإيجار', 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2027-01-10']]);
    remind($this->workspace);
    setPreference($this->owner, $this->workspace, ['groups' => [['key' => 'scheduled_due', 'email' => true]]]);
    ($this->morning)('2027-01-10 07:00:00');
    Mail::assertSent(SummaryMail::class, fn (SummaryMail $mail) => str_contains($mail->render(), "<bdi dir=\"{$way}\">{$sentence}</bdi>"));
})->with([
    'English' => ['en', "\u{2068}الإيجار\u{2069} is due today", 'ltr'],
    'Arabic' => ['ar', "\u{2068}Internet\u{2069} مستحق اليوم", 'rtl'],
]);

it('leaves out what is over, read, or not theirs any more, and sends nothing when nothing is left', function (Closure $change) {
    Mail::fake();
    $member = Tenants::member($this->workspace, Role::ADMIN);
    setPreference($member, $this->workspace, ['groups' => [['key' => 'dues', 'email' => true]]]);
    $due = ($this->due)('2027-01-10');
    remind($this->workspace);
    $change->call($this, $due, $member);
    ($this->morning)('2027-01-10 07:00:00');
    Mail::assertNothingSent();
})->with([
    'paid' => fn (Due $due) => Tenants::within($this->workspace, fn () => app(RecordDuePayment::class)->handle($due, ['account_id' => $this->account->id]), as: $this->owner),
    'read' => fn (Due $due, User $member) => Tenants::as($this, $member, $this->workspace)->postJson('/api/v1/notifications/read-all')->assertOk(),
    'another role' => fn (Due $due, User $member) => Tenants::within($this->workspace, fn () => DB::table('workspace_members')->where('user_id', $member->id)->update(['role_id' => Role::system(Role::VIEWER)->id])),
    'address not confirmed' => fn (Due $due, User $member) => $member->forceFill(['email_verified_at' => null])->save(),
    'account deleted' => fn (Due $due, User $member) => $member->delete(),
]);

it('sums up the week on its first day, beside the week before', function () {
    Mail::fake();
    $home = Tenants::within($this->workspace, fn () => Category::query()->create(['name' => 'Home', 'kind' => 'expense']));
    $on = fn (string $day, int $amount, ?string $category = null) => Transactions::expense($this->workspace, $this->account, $amount, ['occurred_on' => $day, ...($category ? ['lines' => [['category_id' => $category]]] : [])]);
    Carbon::setTestNow('2027-01-22 20:00:00');
    Transactions::income($this->workspace, $this->account, 2700000, ['occurred_on' => '2027-01-16']);
    $on('2027-01-22', 865000, $home->id);
    $on('2027-01-18', 120000);
    $on('2027-01-15', 1105000, $home->id); // The week before.
    repeatingItem($this->workspace, $this->account, ['title' => 'Internet', 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2027-01-24']]);
    repeatingItem($this->workspace, $this->account, ['title' => 'Far away', 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2027-01-30']]);
    ($this->due)('2027-01-19', 'Mona');
    setPreference($this->owner, $this->workspace, ['digests' => ['weekly' => true]]);

    foreach (['2027-01-21', '2027-01-22', '2027-01-23', '2027-01-23', '2027-01-24'] as $day) {
        ($this->morning)("{$day} 07:00:00");
    }
    Mail::assertSentCount(1);
    Mail::assertSent(SummaryMail::class, function (SummaryMail $mail) {
        $mail->assertHasSubject('Your week, Omar');
        $mail->assertSeeInOrderInHtml(['Last week', 'EGP 1,200 less than the week before', 'Came in', 'EGP +27,000', 'Went out', 'EGP 9,850', 'Home', 'EGP 2,400 less than the week before', 'EGP 8,650',
            'Without a category', 'EGP 1,200', 'Coming up', 'Internet', 'Tomorrow', 'EGP 5,000', 'Late', 'Mona', 'January 19', 'EGP 1,500.50']);
        $mail->assertDontSeeInHtml('Far away');
        // On a phone an amount goes under the other one. It never breaks after "EGP".
        expect(preg_match_all('~white-space:nowrap;[^<]*">(?:Came in<br>|Went out<br>)?<bdi[^>]*>EGP ~', $mail->render()))->toBe(preg_match_all('~<bdi[^>]*>EGP ~', $mail->render()));

        return true;
    });
});

it('sums up the month on the 1st, in Arabic from right to left', function () {
    Mail::fake();
    $this->owner->update(['locale' => 'ar']);
    Transactions::expense($this->workspace, $this->account, 985000, ['occurred_on' => '2027-01-09']);
    setPreference($this->owner, $this->workspace, ['digests' => ['monthly' => true]]);
    ($this->morning)('2027-01-31 07:00:00');
    Mail::assertNothingSent();
    ($this->morning)('2027-02-01 07:00:00');
    Mail::assertSent(SummaryMail::class, function (SummaryMail $mail) {
        $mail->assertHasSubject('شهرك يا Omar');
        $mail->assertSeeInHtml('dir="rtl"', false);
        $mail->assertSeeInOrderInHtml(['الشهر الماضي', 'دخل', 'خرج', "\u{2066}9,850\u{2069} ج.م", 'بدون تصنيف', 'افتح التطبيق', 'أوقفه']);

        return true;
    });
});

it('sends no summary when nothing happened, and gives each member only what they see', function () {
    Mail::fake();
    $admin = Tenants::member($this->workspace, Role::ADMIN);
    $limited = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Bills', ['scheduled.view', 'accounts.view']));
    foreach ([$this->owner, $admin, $limited] as $user) {
        setPreference($user, $this->workspace, ['digests' => ['weekly' => true]]);
    }
    ($this->morning)('2027-01-16 07:00:00');
    Mail::assertNothingSent();

    Carbon::setTestNow('2027-01-22 07:00:00');
    $private = Accounts::make($this->workspace, ['visibility' => 'private', 'opening_on' => '2026-01-01'], 1000000, as: $admin);
    Transactions::expense($this->workspace, $private, 77700, ['occurred_on' => '2027-01-18'], as: $admin);
    repeatingItem($this->workspace, $private, ['title' => 'Gift', 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2027-01-25']], by: $admin);
    repeatingItem($this->workspace, $this->account, ['title' => 'Internet', 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2027-01-25']]);
    ($this->morning)('2027-01-23 07:00:00');
    Mail::assertSentCount(3);
    $to = fn (User $user, Closure $check) => Mail::assertSent(SummaryMail::class, function (SummaryMail $mail) use ($user, $check) {
        return $mail->hasTo($user->email) && $check($mail->render());
    });
    $to($admin, fn (string $html) => str_contains($html, 'EGP 777') && str_contains($html, 'Gift') && str_contains($html, 'Internet'));
    $to($this->owner, fn (string $html) => ! str_contains($html, 'EGP 777') && ! str_contains($html, 'Gift') && str_contains($html, 'Internet'));
    $to($limited, fn (string $html) => ! str_contains($html, 'Went out') && str_contains($html, 'Internet'));
});

it('stops at the number of emails for a day, in all workspaces together, and says so without an address', function () {
    Mail::fake();
    Log::spy();
    config(['notifications.daily_emails' => 2]);
    $members = [$this->owner, Tenants::member($this->workspace, Role::ADMIN), Tenants::member($this->workspace, Role::ADMIN)];
    foreach ($members as $member) {
        setPreference($member, $this->workspace, ['groups' => [['key' => 'dues', 'email' => true]]]);
    }
    ($this->due)('2027-01-10');
    remind($this->workspace);
    ($this->morning)('2027-01-10 07:00:00');
    Mail::assertSentCount(2);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $context === ['kind' => 'daily', 'workspace_id' => $this->workspace->id]
        && ! str_contains($message, '@'));
    // In the app nobody misses anything, and the next day counts anew.
    expect(listFor($members[2], $this->workspace))->toHaveCount(1);
    ($this->due)('2027-01-11');
    Carbon::setTestNow('2027-01-11 06:00:00');
    remind($this->workspace);
    ($this->morning)('2027-01-11 07:00:00');
    Mail::assertSentCount(4);
});

it('gives one person a share of the emails of a day, and not those of the others', function () {
    Mail::fake();
    config(['notifications.daily_emails' => 4, 'notifications.daily_emails_each' => 3]);
    $send = fn ($workspace, User $user) => Tenants::within($workspace, fn () => app()->call([new SendSummary($user->id, 'daily', '2027-01-10'), 'handle']));
    $workspaces = [$this->workspace, ...array_map(fn () => Tenants::workspace($this->owner, ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']), range(1, 4))];
    foreach ($workspaces as $workspace) {
        Tenants::within($workspace, fn () => app(CreateDue::class)->handle([...dueData(contactOf($workspace, 'Mona')), 'due_on' => '2027-01-10', 'amount' => Money::of(150050, 'EGP')]), as: $this->owner);
        setPreference($this->owner, $workspace, ['groups' => [['key' => 'dues', 'email' => true]]]);
        remind($workspace);
    }
    $member = Tenants::member($this->workspace, Role::ADMIN);
    setPreference($member, $this->workspace, ['groups' => [['key' => 'dues', 'email' => true]]]);
    remind($this->workspace);

    Carbon::setTestNow('2027-01-10 07:00:00');
    foreach ($workspaces as $workspace) {
        $send($workspace, $this->owner);
    }
    Mail::assertSentCount(3);
    // What the owner did not get took nothing away.
    $send($this->workspace, $member);
    Mail::assertSentCount(4);
});

it('counts an email once, also when its first try failed before or after it was counted', function () {
    config(['notifications.daily_emails' => 1]);
    foreach ([$this->owner, $other = Tenants::member($this->workspace, Role::ADMIN)] as $user) {
        setPreference($user, $this->workspace, ['groups' => [['key' => 'dues', 'email' => true]]]);
    }
    ($this->due)('2027-01-10');
    remind($this->workspace);
    Carbon::setTestNow('2027-01-10 07:00:00');
    $try = function (User $user, int $attempt): void {
        Tenants::within($this->workspace, function () use ($user, $attempt): void {
            $job = new SendSummary($user->id, 'daily', '2027-01-10');
            $job->setJob(Mockery::mock(Job::class, ['attempts' => $attempt]));
            app()->call([$job, 'handle']);
        });
    };
    $real = Mail::getFacadeRoot();
    Mail::shouldReceive('to->send')->once()->andThrow(new TransportException('down'));
    expect(fn () => $try($this->owner, 1))->toThrow(RuntimeException::class, 'could not be mailed');
    Mail::swap($real);
    Mail::fake();
    // Its first try never came as far as the count.
    $try($other, 2);
    Mail::assertNothingSent();
    $try($this->owner, 2);
    Mail::assertSentCount(1);
});

it('does not call an invoice late whose whole payment waits', function () {
    Mail::fake();
    [$paid, $open] = array_map(fn (string $name) => invoiceOf($this->workspace, ['contact_id' => contactOf($this->workspace, $name, ['is_client' => true])->id, 'due_on' => '2027-01-20'], 1200000, true), ['Nile', 'Delta']);
    Carbon::setTestNow('2027-01-22 07:00:00');
    Tenants::as($this, $this->owner, $this->workspace)->withHeader('Idempotency-Key', 'pay-1')
        ->postJson("/api/v1/invoices/{$paid->id}/pay", ['account_id' => $this->account->id, 'status' => 'pending'])->assertSuccessful();
    setPreference($this->owner, $this->workspace, ['digests' => ['weekly' => true]]);
    ($this->morning)('2027-01-23 07:00:00');
    Mail::assertSent(SummaryMail::class, fn (SummaryMail $mail) => str_contains($mail->render(), $open->number) && ! str_contains($mail->render(), $paid->number));
});

it('sends no email at night when the queue was behind', function () {
    Mail::fake();
    Queue::fake();
    ($this->due)('2027-01-10');
    Carbon::setTestNow('2027-01-10 19:30:00');
    foreach (StopLink::KINDS as $kind) {
        Tenants::within($this->workspace, fn () => app()->call([new SendSummary($this->owner->id, $kind, '2027-01-10'), 'handle']));
    }
    Mail::assertNothingSent();
    expect(Queue::pushed(SendSummary::class)->map(fn (SendSummary $job) => [$job->kind, $job->delay->getTimestamp()])->all())
        ->toBe([['weekly', strtotime('2027-01-11 07:00:00 UTC')], ['monthly', strtotime('2027-01-11 07:00:00 UTC')]]);
});

it('says nothing of the address when the mail server refuses', function () {
    setPreference($this->owner, $this->workspace, ['groups' => [['key' => 'dues', 'email' => true]]]);
    ($this->due)('2027-01-10');
    remind($this->workspace);
    Carbon::setTestNow('2027-01-10 07:00:00');
    Mail::shouldReceive('to->send')->andThrow(new TransportException("No such user <{$this->owner->email}>", 550));
    expect(fn () => Tenants::within($this->workspace, fn () => app()->call([new SendSummary($this->owner->id, 'daily', '2027-01-10'), 'handle'])))
        ->toThrow(fn (RuntimeException $e) => expect($e->getMessage())->toContain('code 550')->not->toContain('@')->and($e->getPrevious())->toBeNull());
});

it('has a link that stops exactly this email without signing in', function (string $kind) {
    $member = Tenants::member($this->workspace, Role::ADMIN);
    foreach ([$this->owner, $member] as $user) {
        setPreference($user, $this->workspace, ['groups' => [['key' => 'dues', 'email' => true], ['key' => 'invoices', 'email' => true, 'push' => false]], 'digests' => ['weekly' => true, 'monthly' => true]]);
    }
    $on = function (User $user): array {
        return Tenants::within($this->workspace, function () use ($user): array {
            $preferences = Preferences::of($user->id);
            $email = NotificationPreference::query()->where('user_id', $user->id)->whereIn('event_key', ['dues', 'invoices'])->where('channels->email', true)->count();

            return ['daily' => $email === 2, 'weekly' => $preferences->digest('digest.weekly'), 'monthly' => $preferences->digest('digest.monthly')];
        });
    };
    $mail = new SummaryMail($this->workspace->id, $this->owner, $kind, ['money' => null, 'sections' => []]);
    $headers = $mail->headers()->text;
    $url = trim($headers['List-Unsubscribe'], '<>');
    expect($headers['List-Unsubscribe-Post'])->toBe('List-Unsubscribe=One-Click')->and($mail->render())->toContain(e($url))->toContain('/app/settings/notifications');

    Auth::forgetGuards();
    $this->flushHeaders();
    $all = ['daily' => true, 'weekly' => true, 'monthly' => true];
    // Opening it only asks: mail programs open links by themselves.
    $this->get($url)->assertOk()->assertSee('Stop this email?')->assertSee('<form method="post">', false)->assertHeader('Referrer-Policy', 'no-referrer');
    expect($on($this->owner))->toBe($all);
    $this->post($url, ['List-Unsubscribe' => 'One-Click'])->assertOk()->assertSee('It is stopped');
    $this->post($url)->assertOk();
    expect($on($this->owner))->toBe([...$all, $kind => false])->and($on($member))->toBe($all);
    // Push is as it was.
    expect(Tenants::within($this->workspace, fn () => NotificationPreference::query()->where('user_id', $this->owner->id)->where('event_key', 'invoices')->sole()->channels['push']))->toBeFalse();
})->with(StopLink::KINDS);

it('takes no link that was made up or changed', function () {
    $member = Tenants::member($this->workspace, Role::ADMIN);
    foreach ([$this->owner, $member] as $user) {
        setPreference($user, $this->workspace, ['digests' => ['weekly' => true, 'monthly' => true]]);
    }
    $url = StopLink::to($this->workspace->id, $this->owner->id, 'weekly', 'ar');
    $forged = [
        'another person' => str_replace($this->owner->id, $member->id, $url),
        'another kind' => str_replace('kind=weekly', 'kind=monthly', $url),
        'another workspace' => str_replace($this->workspace->id, Tenants::workspace($this->owner)->id, $url),
        'no signature' => preg_replace('/&?signature=[^&]+/', '', $url),
        'more' => $url.'&user='.$member->id,
        'nothing' => url('/emails/stop'),
        'a list' => url('/emails/stop?user[]=1&kind[]=x&signature[]=y'),
    ];
    Auth::forgetGuards();
    foreach ($forged as $link) {
        $this->flushHeaders()->get($link)->assertForbidden()->assertSee('هذا الرابط لا يعمل')->assertDontSee('<form', false);
        $this->post($link)->assertForbidden();
    }
    expect(Tenants::within($this->workspace, fn () => NotificationPreference::query()->where('event_key', 'like', 'digest.%')->where('channels->email', true)->count()))->toBe(4);

    // Somebody whose account or workspace is gone sees the same page and no error.
    $this->owner->delete();
    $this->post($url)->assertOk();
    expect(Tenants::within($this->workspace, fn () => NotificationPreference::query()->where('event_key', 'digest.weekly')->where('channels->email', true)->count()))->toBe(2);
});
