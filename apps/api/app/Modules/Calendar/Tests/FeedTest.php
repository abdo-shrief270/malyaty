<?php

use App\Logging\PrivateLineFormatter;
use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Auth\Actions\ResetPassword;
use App\Modules\Auth\Actions\SignOutEverywhere;
use App\Modules\Auth\Actions\UpdateProfile;
use App\Modules\Calendar\Actions\CreateFeed;
use App\Modules\Calendar\Models\CalendarFeed;
use App\Modules\Calendar\Support\ICalendar;
use App\Modules\Contacts\Actions\RecordDuePayment;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Activity\ImpersonationContext;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Scheduled\Actions\ConfirmOccurrence;
use App\Modules\Tenancy\Actions\RemoveMember;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    Carbon::setTestNow('2026-12-12 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    $this->workspace->owner->forceFill(['locale' => 'en'])->save();
    Features::enable($this->workspace, 'calendar');
    $this->bank = Accounts::make($this->workspace, [], 1000000);
    $this->client = fn ($user = null, $workspace = null) => Tenants::as($this, $user ?? $this->workspace->owner, $workspace ?? $this->workspace);
    // A phone: nobody is signed in and no workspace is named.
    $this->phone = function (string $path, array $headers = []) {
        app('auth')->forgetGuards();

        return $this->flushHeaders()->get($path, $headers);
    };
    $this->read = function (string $path): array {
        $answer = ($this->phone)($path)->assertOk()->assertHeader('Content-Type', 'text/calendar; charset=utf-8');

        return readCalendar($answer->getContent());
    };
});

it('makes, shows, changes and takes back a feed', function () {
    $created = ($this->client)()->postJson('/api/v1/calendar-feeds', ['name' => 'Money'])->assertCreated()->assertContract();
    $feed = $created->json('data');
    expect($feed)->toBe(['id' => $feed['id'], 'name' => 'Money', 'include' => ['in', 'out', 'dues'], 'shows_amounts' => false, 'can' => ['update' => true, 'delete' => true], 'created_at' => '2026-12-12T10:00:00Z']);
    $token = Str::afterLast($created->json('meta.url'), '/');

    // Never again, and kept nowhere.
    ($this->client)()->getJson('/api/v1/calendar-feeds')->assertOk()->assertContract()->assertExactJson(['data' => [$feed]]);
    ($this->client)()->getJson("/api/v1/calendar-feeds/{$feed['id']}")->assertOk()->assertContract()->assertExactJson(['data' => $feed]);
    $row = (array) DB::table('calendar_feeds')->sole();
    expect(json_encode([$row, DB::table('activity_log')->get(), DB::table('idempotency_keys')->get()]))->not->toContain(substr($token, 26))->and($row['token_hash'])->toBe(hash('sha256', $token));

    ($this->client)()->patchJson("/api/v1/calendar-feeds/{$feed['id']}", ['name' => 'Bills', 'include' => ['dues', 'out'], 'shows_amounts' => true])->assertOk()->assertContract()
        ->assertJsonPath('data.include', ['out', 'dues'])->assertJsonPath('data.shows_amounts', true)->assertJsonMissingPath('meta');
    ($this->client)()->patchJson("/api/v1/calendar-feeds/{$feed['id']}", ['name' => 'Bills'])->assertOk();
    expect(($this->read)("/api/v1/ics/{$token}")['properties']['X-WR-CALNAME'])->toBe('Bills');
    ($this->client)()->deleteJson("/api/v1/calendar-feeds/{$feed['id']}")->assertNoContent()->assertContract();
    ($this->phone)("/api/v1/ics/{$token}")->assertApiError(404, 'not_found');
    foreach (['getJson', 'patchJson', 'deleteJson'] as $method) {
        ($this->client)()->{$method}("/api/v1/calendar-feeds/{$feed['id']}", $method === 'patchJson' ? ['name' => 'X'] : [])->assertApiError(404, 'not_found')->assertContract();
    }
    expect(logOf($this->workspace, $feed['id'])->pluck('action')->all())->toBe(['calendar_feed.created', 'calendar_feed.updated', 'calendar_feed.deleted']);
});

it('refuses what is no feed', function (array $data, string $field) {
    ($this->client)()->postJson('/api/v1/calendar-feeds', $data)->assertValidationFailed([$field])->assertContract();
    expect(DB::table('calendar_feeds')->count())->toBe(0);
})->with([[[], 'name'], [['name' => str_repeat('x', 101)], 'name'], [['name' => "a\nb"], 'name'], [['name' => 'X', 'include' => []], 'include'], [['name' => 'X', 'include' => ['all']], 'include.0'],
    [['name' => 'X', 'include' => ['in', 'in']], 'include.0'], [['name' => 'X', 'shows_amounts' => 'yes'], 'shows_amounts']]);

it('has what is to come and what was planned in the last month', function () {
    Carbon::setTestNow('2026-10-01 10:00:00');
    $rent = monthly($this->workspace, $this->bank, 'Rent; home, and "garage" \\ a', 850000, '2026-10-10');
    monthly($this->workspace, $this->bank, 'Salary', 123456, '2026-11-20', 'salary', ['posting_mode' => 'auto']);
    $due = owed($this->workspace, 'payable', 5000, '2026-12-01', 'Loan');
    Carbon::setTestNow('2026-12-12 10:00:00');
    $this->artisan('scheduled:process --all')->assertSuccessful();
    Transactions::expense($this->workspace, $this->bank, 9, ['occurred_on' => '2026-12-03', 'description' => 'Coffee']);
    $path = feedOf($this, $this->workspace, data: ['shows_amounts' => true]);

    $events = ($this->read)($path)['events'];
    $uid = fn (string $day) => 'scheduled_occurrence-'.occurrenceOf($this->workspace, $rent, $day)->id;
    $name = Tenants::within($this->workspace, fn () => $due->contact()->value('name'));
    expect(json_encode($events))->not->toContain('Coffee')->and($events)->not->toHaveKey($uid('2026-10-10'))->not->toHaveKey($uid('2026-11-10'))
        ->and($events[$uid('2026-12-10')])->toBe(['on' => '2026-12-10', 'summary' => 'Rent; home, and "garage" \\ a, EGP 8,500', 'description' => 'To pay'])
        ->and($events["due-{$due->id}"])->toBe(['on' => '2026-12-01', 'summary' => 'Loan, EGP 50', 'description' => "To pay\n{$name}"])
        ->and(array_column(array_filter($events, fn (array $event) => str_starts_with($event['summary'], 'Rent')), 'on'))->toHaveCount(13)->toContain('2027-12-10')->not->toContain('2028-01-10')
        ->and(array_column($events, 'summary'))->toContain('Salary, EGP 1,234.56');

    // Recorded two days late, it is the same event. A part of the due is one of its own.
    Tenants::within($this->workspace, function () use ($rent, $due) {
        app(ConfirmOccurrence::class)->handle(occurrenceOf($this->workspace, $rent, '2026-12-10'));
        app(RecordDuePayment::class)->handle($due, ['account_id' => $this->bank->id, 'amount' => Money::of(2000, 'EGP'), 'occurred_on' => '2026-12-11', 'status' => 'posted']);
    }, as: $this->workspace->owner);
    $after = ($this->read)($path)['events'];
    expect($after[$uid('2026-12-10')]['description'])->toBe('Paid')->and($after["due-{$due->id}"]['summary'])->toBe('Loan, EGP 30')
        ->and(array_diff_key($events, $after))->toBe([])->and(array_values(array_diff_key($after, $events)))->toHaveCount(1)->and(array_values(array_diff_key($after, $events))[0])->toMatchArray(['on' => '2026-12-11', 'description' => "Paid\n{$name}"]);
});

it('shows what it is asked for, and amounts only when it is asked', function () {
    monthly($this->workspace, $this->bank, 'Salary', 7654321, '2026-12-28', 'salary');
    monthly($this->workspace, $this->bank, 'Rent', 8765432, '2026-12-29');
    owed($this->workspace, 'receivable', 9876543, '2026-12-30', 'Logo');
    owed($this->workspace, 'payable', 1987654, '2026-12-31', 'Print');
    $titles = fn (array $include) => array_values(array_unique(array_column(($this->read)(feedOf($this, $this->workspace, data: ['include' => $include]))['events'], 'summary')));
    expect($titles(['in']))->toBe(['Salary'])->and($titles(['out']))->toBe(['Rent'])->and($titles(['dues']))->toBe(['Logo', 'Print'])->and($titles(['in', 'out', 'dues']))->toBe(['Salary', 'Rent', 'Logo', 'Print']);
    $text = ($this->phone)(feedOf($this, $this->workspace))->assertOk()->getContent();
    foreach (['7654321', '76,543', '76543', '87,654', '98,765', '19,876', 'EGP'] as $amount) {
        expect($text)->not->toContain($amount);
    }
});

it('speaks the language of the member, and folds Arabic between the letters', function () {
    $this->workspace->owner->forceFill(['locale' => 'ar'])->save();
    $title = 'إيجار الشقة الجديدة في مدينة نصر مع مصاريف الصيانة والحراسة والنظافة 🏠 لكل شهر';
    monthly($this->workspace, $this->bank, $title, 850050, '2026-12-28');
    $path = feedOf($this, $this->workspace, data: ['name' => 'فلوسي، كل شهر', 'shows_amounts' => true]);
    $calendar = ($this->read)($path);
    expect($calendar['properties']['X-WR-CALNAME'])->toBe('فلوسي، كل شهر')->and(array_values($calendar['events'])[0])->toBe(['on' => '2026-12-28', 'summary' => "{$title}، 8,500.50 EGP", 'description' => 'مطلوب دفعه']);
});

it('writes calendars that a strict reader takes, whatever the words are', function () {
    $letters = ['a', ' ', ';', ',', ':', '\\', '"', "\n", "\r\n", "\t", "\x07", 'ع', 'ً', '€', '🏠', "\u{200F}", '\n', '=', '-'];
    mt_srand(302);
    $events = $wanted = [];
    for ($n = 0; $n < 400; $n++) {
        $text = implode('', array_map(fn () => $letters[mt_rand(0, count($letters) - 1)], range(0, mt_rand(1, 120))));
        $events[] = ['uid' => 'scheduled_occurrence-'.$n, 'on' => '2026-12-12', 'summary' => $text, 'description' => strrev('abc').$text];
        $wanted[] = str_replace(["\r\n", "\r", "\x07", "\t"], ["\n", "\n", '', ''], $text);
    }
    expect(array_column(readCalendar(ICalendar::write('X', 'ar', '2026-12-12', $events))['events'], 'summary'))->toBe($wanted)
        ->and(readCalendar(ICalendar::write('X', 'en', '2026-12-12', []))['events'])->toBe([]);
});

it('can be kept for an hour, and says when nothing has changed', function () {
    monthly($this->workspace, $this->bank, 'Rent', 100, '2026-12-28');
    $path = feedOf($this, $this->workspace);
    $first = ($this->phone)($path)->assertOk();
    expect($first->headers->get('Cache-Control'))->toContain('private')->toContain('max-age=3600')->not->toContain('public')->and($first->headers->getCookies())->toBe([]);
    $etag = (string) $first->headers->get('ETag');
    Carbon::setTestNow('2026-12-12 15:00:00');
    expect(($this->phone)($path, ['If-None-Match' => $etag])->assertStatus(304)->assertContract()->getContent())->toBe('');
    monthly($this->workspace, $this->bank, 'Water', 100, '2026-12-28');
    ($this->phone)($path, ['If-None-Match' => $etag])->assertOk();
});

it('shows only what the member may see at that moment', function () {
    $mona = Tenants::member($this->workspace);
    $secret = Accounts::make($this->workspace, ['visibility' => 'private'], as: $mona);
    monthly($this->workspace, $secret, 'Secret rent', 1, '2026-12-28', by: $mona);
    monthly($this->workspace, $this->bank, 'Rent', 1, '2026-12-28');
    Transactions::transfer($this->workspace, $secret, $this->bank, 5, ['status' => 'pending', 'occurred_on' => '2026-12-20', 'description' => 'Shared words'], as: $mona);
    [$hers, $owners] = [feedOf($this, $this->workspace, $mona), feedOf($this, $this->workspace)];
    $titles = fn (string $path) => array_values(array_unique(array_column(($this->read)($path)['events'], 'summary')));
    expect($titles($hers))->toBe(['Secret rent', 'Rent'])->and($titles($owners))->toBe(['Shared words', 'Rent']);

    // Her role loses the scheduled items.
    $role = Tenants::role($this->workspace, 'Less', ['calendar.view', 'transactions.view']);
    DB::table('workspace_members')->where('user_id', $mona->id)->update(['role_id' => $role->id]);
    expect($titles($hers))->toBe([]);
});

it('ends with everything that it rests on, and always says the same', function (Closure $end, bool $comesBack) {
    $mona = Tenants::member($this->workspace);
    $path = feedOf($this, $this->workspace, $mona);
    ($this->read)($path);
    $unknown = ($this->phone)('/api/v1/ics/'.Str::random(66))->assertApiError(404, 'not_found')->assertContract()->getContent();
    $back = $end($this, $mona);
    foreach ([$path, '/api/v1/ics/x', "/api/v1/ics/{$this->workspace->id}".Str::random(40), substr($path, 0, -1), $path.'x', str_replace($this->workspace->id, strtoupper($this->workspace->id), $path)] as $gone) {
        expect(($this->phone)($gone)->assertStatus(404)->getContent())->toBe($unknown);
    }
    if ($comesBack) {
        $back();
        ($this->read)($path);
    }
})->with([
    'the member left' => [function ($test, $mona) {
        Tenants::within($test->workspace, fn () => app(RemoveMember::class)->handle(WorkspaceMember::query()->where('user_id', $mona->id)->sole()), as: $test->workspace->owner);
        // Back again, with a new membership.
        Tenants::member($test->workspace, user: $mona);
    }, false],
    'the member is suspended' => [function ($test, $mona) {
        $set = fn (string $status) => DB::table('workspace_members')->where('user_id', $mona->id)->update(['status' => $status]);
        $set('suspended');

        return fn () => $set('active');
    }, true],
    'the user is suspended' => [function ($test, $mona) {
        $mona->delete();

        return fn () => $mona->restore();
    }, true],
    'the module is off' => [function ($test) {
        Features::disable($test->workspace, 'calendar');

        return fn () => Features::enable($test->workspace, 'calendar');
    }, true],
    'the role lost it' => [fn ($test, $mona) => DB::table('workspace_members')->where('user_id', $mona->id)->update(['role_id' => Tenants::role($test->workspace, 'Less', ['transactions.view'])->id]), false],
    'the feed is gone' => [function ($test, $mona) {
        $id = ($test->client)($mona)->getJson('/api/v1/calendar-feeds')->json('data.0.id');
        ($test->client)($mona)->deleteJson("/api/v1/calendar-feeds/{$id}")->assertNoContent();
    }, false],
]);

it('is one member\'s own, and the log tells nobody else', function () {
    $mona = Tenants::member($this->workspace);
    $activity = fn () => ($this->client)()->getJson('/api/v1/activity?limit=100')->assertOk()->json('data');
    $before = $activity();
    feedOf($this, $this->workspace, $mona);
    $id = ($this->client)($mona)->getJson('/api/v1/calendar-feeds')->json('data.0.id');
    ($this->client)()->getJson('/api/v1/calendar-feeds')->assertOk()->assertExactJson(['data' => []]);
    foreach (['getJson', 'patchJson', 'deleteJson'] as $method) {
        ($this->client)()->{$method}("/api/v1/calendar-feeds/{$id}", $method === 'patchJson' ? ['name' => 'X'] : [])->assertApiError(404, 'not_found');
    }
    ($this->client)($mona)->deleteJson("/api/v1/calendar-feeds/{$id}")->assertNoContent();
    expect($activity())->toBe($before);
});

it('ends with the password, in every workspace and for nobody else', function (Closure $revoke) {
    $mona = Tenants::member($this->workspace, Role::ADMIN);
    $own = Tenants::workspace($mona);
    Features::enable($own, 'calendar');
    $theirs = feedOf($this, $this->workspace);
    $hers = [feedOf($this, $this->workspace, $mona), feedOf($this, $this->workspace, $mona), feedOf($this, $own, $mona)];
    // Also where the module is off now and comes back.
    Features::disable($own, 'calendar');
    RestrictedDatabaseRole::assume();
    $revoke($mona);
    Features::enable($own, 'calendar');
    foreach ($hers as $path) {
        ($this->phone)($path)->assertApiError(404, 'not_found');
    }
    ($this->phone)($theirs)->assertOk();

    $ended = fn ($user) => array_values(array_filter(($this->client)($user)->getJson('/api/v1/activity')->assertOk()->json('data'), fn (array $entry) => $entry['action'] === 'calendar_feed.deleted'));
    expect($ended($mona))->toHaveCount(2)->and(array_column($ended($mona), 'user'))->toBe([null, null])->and($ended(null))->toBe([]);
})->with([
    'a reset' => [fn ($mona) => app(ResetPassword::class)->handle($mona->email, Password::broker()->createToken($mona), 'another-Secret-4711')],
    'signed out everywhere' => [fn ($mona) => app(SignOutEverywhere::class)->handle($mona)],
    'a new password' => [fn ($mona) => app(UpdateProfile::class)->handle(request(), $mona, ['password' => 'another-Secret-4711'])],
]);

it('keeps the feeds when only the name changes', function () {
    $path = feedOf($this, $this->workspace);
    app(UpdateProfile::class)->handle(request(), $this->workspace->owner, ['name' => 'Somebody']);
    ($this->phone)($path)->assertOk();
});

it('writes no token when reading a feed fails', function () {
    $path = feedOf($this, $this->workspace);
    $token = Str::afterLast($path, '/');
    $file = tempnam(sys_get_temp_dir(), 'log');
    // As in production: with the stack trace, in which PHP cuts arguments. What is left of a path is not enough to open it.
    config(['logging.default' => 'feed_test', 'logging.channels.feed_test' => ['driver' => 'single', 'path' => $file, 'formatter' => PrivateLineFormatter::class]]);
    DB::listen(fn ($query) => str_contains($query->sql, 'from "calendar_feeds"') && throw new RuntimeException('The database is gone'));
    ($this->phone)($path)->assertStatus(500);
    $log = (string) file_get_contents($file);
    unlink($file);
    expect($log)->toContain('The database is gone')->toContain('FeedAccess')->not->toContain(substr($token, 26, 12))->not->toContain(substr($token, 0, 15));
});

it('asks for the permissions, allows ten, and makes none for support', function () {
    $viewer = Tenants::member($this->workspace, Role::VIEWER);
    ($this->client)($viewer)->postJson('/api/v1/calendar-feeds', ['name' => 'X'])->assertApiError(403, 'forbidden')->assertContract();
    ($this->client)($viewer)->getJson('/api/v1/calendar-feeds')->assertOk();
    $none = Tenants::member($this->workspace, Tenants::role($this->workspace, 'None', ['transactions.view']));
    ($this->client)($none)->getJson('/api/v1/calendar-feeds')->assertApiError(403, 'forbidden')->assertContract();

    $support = app(ImpersonationContext::class);
    $support->begin($viewer->id, '01jaaaaaaaaaaaaaaaaaaaaaaa');
    expect(fn () => Tenants::within($this->workspace, fn () => app(CreateFeed::class)->handle(['name' => 'X']), as: $this->workspace->owner))->toThrow(fn (ApiException $e) => expect([$e->status, $e->errorCode])->toBe([403, 'impersonation_forbidden']));
    $support->forget();

    for ($i = 0; $i < 10; $i++) {
        feedOf($this, $this->workspace);
    }
    ($this->client)()->postJson('/api/v1/calendar-feeds', ['name' => 'X'])->assertApiError(409, 'feed_limit_reached')->assertContract();
    ($this->client)(Tenants::member($this->workspace))->postJson('/api/v1/calendar-feeds', ['name' => 'X'])->assertCreated();
});

it('answers one address only so often, and writes no token anywhere', function () {
    Log::spy();
    $path = feedOf($this, $this->workspace);
    $token = Str::afterLast($path, '/');
    for ($i = 0; $i < 10; $i++) {
        ($this->phone)($path)->assertOk();
    }
    ($this->phone)($path)->assertApiError(429, 'rate_limited')->assertContract();
    ($this->phone)(feedOf($this, $this->workspace))->assertOk();
    $keys = collect(RateLimiter::limiter('calendar-feed')(tap(request()->duplicate(), fn ($request) => $request->setRouteResolver(fn () => new class($token)
    {
        public function __construct(private string $token) {}

        public function parameter(): string
        {
            return $this->token;
        }
    }))))->pluck('key')->implode(' ');
    expect($keys)->toContain(hash('sha256', $token))->not->toContain(substr($token, 26));
    Log::shouldNotHaveReceived('error');
});

it('stays in its workspace, also in the database, and works as the role of production', function () {
    $other = Tenants::workspace();
    Features::enable($other, 'calendar');
    monthly($this->workspace, $this->bank, 'Rent', 1, '2026-12-28');
    [$path, $theirs] = [feedOf($this, $this->workspace), feedOf($this, $other)];
    RestrictedDatabaseRole::assume();
    expect(DB::table('calendar_feeds')->count())->toBe(0);
    Tenants::within($this->workspace, function () use ($other) {
        $row = (array) DB::table('calendar_feeds')->sole();
        expect($row['workspace_id'])->toBe($this->workspace->id)->and(DB::table('calendar_feeds')->where('workspace_id', $other->id)->delete())->toBe(0)
            ->and(fn () => DB::transaction(fn () => DB::table('calendar_feeds')->insert([...$row, 'id' => Str::lower((string) Str::ulid()), 'token_hash' => hash('sha256', 'x'), 'workspace_id' => $other->id])))
            ->toThrow(fn (QueryException $e) => expect($e->getCode())->toBe('42501'));
    });
    expect(($this->read)($path)['events'])->toHaveCount(12)->and(($this->read)($theirs)['events'])->toBe([]);
    // The secret of one with the workspace of the other.
    ($this->phone)('/api/v1/ics/'.$other->id.substr(Str::afterLast($path, '/'), 26))->assertApiError(404, 'not_found');
    ($this->client)()->deleteJson('/api/v1/calendar-feeds/'.Tenants::within($this->workspace, fn () => CalendarFeed::query()->sole()->id))->assertNoContent();
});
