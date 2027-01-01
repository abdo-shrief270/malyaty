<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Auth\Models\User;
use App\Modules\Budgets\Events\BudgetThresholdReached;
use App\Modules\Budgets\Models\BudgetAlert;
use App\Modules\Budgets\Support\BudgetNotifications;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Notifications\Actions\QueueMorningMails;
use App\Modules\Notifications\Mail\SummaryMail;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Actions\VoidTransaction;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/../../Projects/Tests/Helpers.php';
require_once __DIR__.'/../../Notifications/Tests/Helpers.php';

// What members are told about thresholds. When one is reached is in AlertTest. The queue runs a job at once here.
beforeEach(function () {
    goToMonth('2026-12');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    $this->owner = $this->workspace->owner;
    Features::enable($this->workspace, 'budgets', 'projects');
    $this->account = Accounts::make($this->workspace);
    $this->food = categoryOf($this->workspace, 'Groceries');
    planBy($this->workspace, 'category_limit');
    $this->client = fn (?User $user = null) => Tenants::as($this, $user ?? $this->owner, $this->workspace);
    $this->limit = fn (array $data = []) => ($this->client)()->postJson('/api/v1/budgets', ['scope_type' => 'category', 'scope_id' => $this->food->id, 'amount' => money(1000), ...$data])->assertCreated()->json('data.id');
    $this->spend = fn (int $amount, array $data = [], $as = null, $account = null) => Transactions::expense($this->workspace, $account ?? $this->account, $amount, ['lines' => [['category_id' => $this->food->id]], ...$data], $as);
    $this->mine = fn (User $user) => Accounts::make($this->workspace, ['visibility' => 'private'], as: $user);
    $this->says = fn (?User $user = null, string $language = 'en') => array_column(listFor($user ?? $this->owner, $this->workspace, $language), 'title');
    // Without the marks around a name.
    $this->plain = fn (string $text) => str_replace(["\u{2068}", "\u{2069}"], '', $text);
});

it('tells everybody who sees budgets, whoever spent it, in the language of each', function () {
    [$member, $viewer] = [Tenants::member($this->workspace), Tenants::member($this->workspace, Role::VIEWER)];
    ($this->limit)();
    ($this->spend)(799);
    expect(listFor($this->owner, $this->workspace))->toBe([]);
    ($this->spend)(51, as: $member);
    foreach ([$this->owner, $member, $viewer] as $user) {
        expect(listFor($user, $this->workspace))->toHaveCount(1)->and(listFor($user, $this->workspace)[0])->toMatchArray([
            'type' => 'budget.threshold', 'icon' => 'gauge', 'tone' => 'neutral', 'title' => '80% of the limit for Groceries is used', 'body' => 'Spent in December',
            'amount' => money(850), 'target' => ['kind' => 'budget_month', 'id' => '2026-12'], 'is_available' => true,
        ]);
    }
    // Who joined later was not there.
    expect(listFor(Tenants::member($this->workspace), $this->workspace))->toBe([]);
    $arabic = listFor($member, $this->workspace, 'ar')[0];
    expect(($this->plain)($arabic['title']))->toBe('استُخدم 80% من حد Groceries')->and($arabic['body'])->toBe('المصروف في ديسمبر');

    ($this->spend)(150);
    expect(listFor($member, $this->workspace)[0])->toMatchArray(['title' => 'The limit for Groceries is all used', 'tone' => 'attention', 'amount' => money(1000)])
        ->and(($this->plain)(($this->says)($member, 'ar')[0]))->toBe('استُخدم حد Groceries كله');
    // From another year it says which.
    goToMonth('2027-01');
    Tenants::within($this->workspace, fn () => Notification::query()->update(['created_at' => now()]));
    expect(listFor($member, $this->workspace)[0]['body'])->toBe('Spent in December 2026');
});

it('tells each threshold once, and only the highest one that is passed in one go', function () {
    ($this->limit)(['alert_thresholds' => [100, 50, 80]]);
    $last = ($this->spend)(550);
    Tenants::within($this->workspace, fn () => app(VoidTransaction::class)->handle($last, 'Twice'), as: $this->owner);
    ($this->spend)(560);
    expect(($this->says)())->toBe(['50% of the limit for Groceries is used']);
    ($this->spend)(900);
    ($this->spend)(1);
    expect(($this->says)())->toBe(['The limit for Groceries is all used', '50% of the limit for Groceries is used'])
        ->and(Tenants::within($this->workspace, fn () => BudgetAlert::query()->count()))->toBe(3);
    // The same alert twice, also on another try of the job.
    $alert = Tenants::within($this->workspace, fn () => BudgetAlert::query()->where('threshold', 100)->firstOrFail());
    tell($this->workspace, BudgetNotifications::THRESHOLD, $alert->id, '2026-12-20');
    expect(toldTo($this->workspace, $this->owner))->toHaveCount(2);
});

it('tells what private spending reached to its owner alone', function () {
    pushIsSetUp();
    Mail::fake();
    [$member, $other] = [Tenants::member($this->workspace), Tenants::member($this->workspace)];
    foreach ([$this->owner, $member, $other] as $user) {
        phoneOf($user, token: "phone-{$user->id}");
        setPreference($user, $this->workspace, ['groups' => [['key' => 'budgets', 'email' => true]]]);
    }
    ($this->limit)();
    ($this->spend)(500);
    ($this->spend)(350, account: ($this->mine)($member), as: $member);
    $alert = Tenants::within($this->workspace, fn () => BudgetAlert::query()->firstOrFail());
    expect($alert->for_user_id)->toBe($member->id)
        ->and(listFor($member, $this->workspace)[0])->toMatchArray(['title' => '80% of the limit for Groceries is used', 'amount' => money(850)]);

    $rows = fn () => Tenants::within($this->workspace, fn () => Notification::query()->pluck('user_id')->all());
    expect($rows())->toBe([$member->id]);
    // Also when somebody else is told by mistake, or a row of theirs should name it.
    tell($this->workspace, BudgetNotifications::THRESHOLD, $alert->id, '2026-12-21');
    expect(array_unique($rows()))->toBe([$member->id]);
    Tenants::within($this->workspace, fn () => Notification::query()->create(['user_id' => $other->id, 'type' => 'budget.threshold', 'subject_type' => 'budget_alert', 'subject_id' => $alert->id, 'data' => ['on' => '2026-12-20'], 'dedupe_key' => 'wrong', 'deliver_at' => now(), 'created_at' => now()]));
    expect(listFor($other, $this->workspace)[0])->toMatchArray(['is_available' => false, 'title' => 'This is not available any more', 'body' => null, 'amount' => null, 'target' => null]);

    foreach ([$this->owner, $member] as $user) {
        $unread = ($this->client)($user)->getJson('/api/v1/notifications/summary')->assertOk()->json('data.unread');
        expect($unread)->toBe($user->is($member) ? 2 : 0);
    }
    expect(listFor($this->owner, $this->workspace))->toBe([]);

    deliverWaiting($this->workspace);
    expect(array_unique(array_column(pushed(), 'token')))->toBe(["phone-{$member->id}"])
        ->and(json_encode(pushed()))->not->toContain('850');
    Carbon::setTestNow('2026-12-21 07:10:00');
    Tenants::within($this->workspace, fn () => app(QueueMorningMails::class)->handle());
    Mail::assertSent(SummaryMail::class, 1);
    Mail::assertSent(SummaryMail::class, fn (SummaryMail $mail) => $mail->hasTo($member->email));
});

it('tells the owner of private spending once, and the others when shared spending gets there', function () {
    $member = Tenants::member($this->workspace);
    ($this->limit)();
    $mine = ($this->mine)($member);
    ($this->spend)(850, account: $mine, as: $member);
    // Shared spending alone gets to 80%, and with the private one to more than all of it.
    ($this->spend)(820);
    expect(($this->says)())->toBe(['80% of the limit for Groceries is used'])
        ->and(($this->says)($member))->toBe(['The limit for Groceries is all used', '80% of the limit for Groceries is used'])
        ->and(listFor($this->owner, $this->workspace)[0]['amount'])->toBe(money(820))
        ->and(listFor($member, $this->workspace)[0]['amount'])->toBe(money(1670));

    // The same threshold, first for themselves and then for everybody.
    goToMonth('2027-01');
    ($this->spend)(50, account: $mine, as: $member);
    ($this->spend)(790);
    expect(($this->says)($member))->toHaveCount(3)->and(($this->says)())->toHaveCount(1);
    ($this->spend)(20);
    expect(($this->says)($member))->toHaveCount(3)->and(($this->says)())->toHaveCount(2);
});

it('tells nobody without the permission, and hides it from who lost it', function () {
    $spender = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Spender', ['accounts.view', 'transactions.view', 'transactions.create']));
    $member = Tenants::member($this->workspace);
    ($this->limit)();
    ($this->spend)(900, as: $spender);
    expect(listFor($spender, $this->workspace))->toBe([])->and(($this->says)($member))->toHaveCount(1)
        ->and(array_column(($this->client)($spender)->getJson('/api/v1/notification-preferences')->assertOk()->json('data.groups'), 'key'))->not->toContain('budgets');

    Tenants::within($this->workspace, fn () => WorkspaceMember::query()->where('user_id', $member->id)->firstOrFail()->update(['role_id' => WorkspaceMember::query()->where('user_id', $spender->id)->value('role_id')]));
    expect(listFor($member, $this->workspace)[0])->toMatchArray(['is_available' => false, 'title' => 'This is not available any more', 'amount' => null, 'target' => null]);
});

it('says nothing while the module is off', function () {
    pushIsSetUp();
    phoneOf($this->owner);
    ($this->limit)();
    // At night, so that the push waits.
    Carbon::setTestNow('2026-12-20 21:00:00');
    ($this->spend)(900);
    Features::disable($this->workspace, 'budgets');
    expect(listFor($this->owner, $this->workspace)[0]['is_available'])->toBeFalse();
    Carbon::setTestNow('2026-12-21 07:10:00');
    deliverWaiting($this->workspace);
    expect(pushed())->toBe([]);
    $alert = Tenants::within($this->workspace, fn () => BudgetAlert::query()->firstOrFail());
    tell($this->workspace, BudgetNotifications::THRESHOLD, $alert->id, '2026-12-22');
    ($this->spend)(900);
    expect(toldTo($this->workspace, $this->owner))->toHaveCount(1)
        ->and(array_column(($this->client)()->getJson('/api/v1/notification-preferences')->assertOk()->json('data.groups'), 'key'))->not->toContain('budgets');
});

it('stays in its workspace', function () {
    $second = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($second, 'budgets');
    Tenants::member($second, user: $this->owner);
    ($this->limit)();
    ($this->spend)(900);
    $alert = Tenants::within($this->workspace, fn () => BudgetAlert::query()->firstOrFail());
    expect(listFor($this->owner, $second))->toBe([])->and(listFor($second->owner, $second))->toBe([]);
    tell($second, BudgetNotifications::THRESHOLD, $alert->id, '2026-12-20');
    expect(toldTo($second, $this->owner))->toBe([])->and(toldTo($second, $second->owner))->toBe([]);
});

it('has a row in the settings, in both languages, that switches it off', function () {
    pushIsSetUp();
    phoneOf($this->owner);
    foreach (['en' => ['Budgets', 'When a limit is nearly or all used'], 'ar' => ['الميزانية', 'عند اقتراب الحد أو استخدامه كله']] as $language => [$name, $description]) {
        $groups = ($this->client)()->withHeader('Accept-Language', $language)->getJson('/api/v1/notification-preferences')->assertOk()->assertContract()->json('data.groups');
        expect(collect($groups)->firstWhere('key', 'budgets'))->toBe(['key' => 'budgets', 'name' => $name, 'description' => $description, 'push' => true, 'email' => false]);
    }
    setPreference($this->owner, $this->workspace, ['groups' => [['key' => 'budgets', 'push' => false]]]);
    ($this->limit)();
    ($this->spend)(900);
    deliverWaiting($this->workspace);
    expect(pushed())->toBe([])->and(($this->says)())->toHaveCount(1);
});

it('sends what is true in the morning, without an amount', function () {
    pushIsSetUp();
    phoneOf($this->owner);
    phoneOf($this->owner, 'ar');
    ($this->limit)();
    // 23:00 in Cairo: it waits. By the morning it is more, or less.
    Carbon::setTestNow('2026-12-20 21:00:00');
    ($this->spend)(850);
    $last = ($this->spend)(200);
    Carbon::setTestNow('2026-12-21 07:10:00');
    deliverWaiting($this->workspace);
    $sent = array_map(fn (array $push) => [($this->plain)($push['title']), $push['body'], $push['data']['kind'], $push['data']['target_id']], pushed());
    expect($sent)->toEqualCanonicalizing([
        ['The limit for Groceries is all used', 'Spent in December', 'budget_month', '2026-12'],
        ['استُخدم حد Groceries كله', 'المصروف في ديسمبر', 'budget_month', '2026-12'],
    ]);

    pushIsSetUp();
    Tenants::within($this->workspace, fn () => app(VoidTransaction::class)->handle($last, 'Wrong'), as: $this->owner);
    $rent = categoryOf($this->workspace, 'Rent');
    ($this->limit)(['scope_id' => $rent->id]);
    Carbon::setTestNow('2026-12-21 21:00:00');
    $wrong = ($this->spend)(900, ['lines' => [['category_id' => $rent->id]]]);
    Tenants::within($this->workspace, fn () => app(VoidTransaction::class)->handle($wrong, 'Wrong'), as: $this->owner);
    Carbon::setTestNow('2026-12-22 07:10:00');
    deliverWaiting($this->workspace);
    expect(pushed())->toBe([]);
});

it('has words for envelopes and groups, in both languages', function () {
    planBy($this->workspace, 'envelope');
    ($this->client)()->putJson('/api/v1/envelopes', ['envelopes' => [['category_id' => $this->food->id, 'amount' => money(100), 'rollover' => true]]])->assertOk();
    ($this->spend)(85);
    expect(listFor($this->owner, $this->workspace)[0])->toMatchArray(['title' => '80% of the envelope Groceries is used', 'amount' => money(85), 'target' => ['kind' => 'budget_month', 'id' => '2026-12']])
        ->and(($this->plain)(($this->says)(language: 'ar')[0]))->toBe('استُخدم 80% من ظرف Groceries');

    planBy($this->workspace, 'percentage', ['needs' => 50, 'wants' => 30, 'savings' => 20]);
    // What was told stays, but that envelope holds no more in this month.
    expect(listFor($this->owner, $this->workspace)[0])->toMatchArray(['title' => '80% of the envelope Groceries is used', 'amount' => null]);
    Transactions::income($this->workspace, $this->account, 1000);
    $words = [
        'needs' => [85, 400, '80% of the part for needs is used', 'The part for needs is all used', 'استُخدم 80% من نسبة الضروريات', 'Spent in December'],
        'wants' => [0, 250, '80% of the part for wants is used', 'The part for wants is all used', 'استُخدم 80% من نسبة الرغبات', 'Spent in December'],
        'savings' => [0, 170, 'Savings reached 80% of their part', 'Savings reached all of their part', 'وصل الادخار إلى 80% من نسبته', 'Saved in December'],
    ];
    foreach ($words as $group => [$before, $amount, $part, $all, $arabic, $body]) {
        $category = $group === 'needs' ? $this->food : categoryOf($this->workspace, $group);
        ($this->client)()->patchJson("/api/v1/categories/{$category->id}", ['budget_group' => $group])->assertOk();
        ($this->spend)($amount, ['lines' => [['category_id' => $category->id]]]);
        expect(listFor($this->owner, $this->workspace)[0])->toMatchArray(['title' => $part, 'body' => $body, 'icon' => 'chart-pie', 'tone' => 'neutral', 'amount' => money($before + $amount)])
            ->and(($this->says)(language: 'ar')[0])->toBe($arabic);
        ($this->spend)(100, ['lines' => [['category_id' => $category->id]]]);
        expect(listFor($this->owner, $this->workspace)[0])->toMatchArray(['title' => $all, 'tone' => $group === 'savings' ? 'neutral' : 'attention']);
    }
});

it('names a project only to who sees projects, and leads to the month it was reached in', function () {
    planBy($this->workspace, 'none');
    $blind = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Planner', ['budgets.view', 'transactions.view', 'accounts.view']));
    $project = projectOf($this->workspace);
    ($this->limit)(['scope_type' => 'project', 'scope_id' => $project->id, 'period' => 'total', 'starts_on' => '2026-12-05', 'ends_on' => '2027-02-10']);
    $line = ['lines' => [['category_id' => $this->food->id, 'project_id' => $project->id]]];
    ($this->spend)(300, [...$line, 'occurred_on' => '2026-12-10']);
    goToMonth('2027-01');
    ($this->spend)(550, $line);
    $told = listFor($this->owner, $this->workspace)[0];
    expect(($this->plain)($told['title']))->toBe("80% of the limit for {$project->name} is used")
        ->and($told)->toMatchArray(['body' => 'Spent from December 5, 2026 to February 10', 'amount' => money(850), 'target' => ['kind' => 'budget_month', 'id' => '2027-01']])
        ->and(listFor($this->owner, $this->workspace, 'ar')[0]['body'])->toBe('المصروف من 5 ديسمبر 2026 إلى 10 فبراير')
        ->and(toldTo($this->workspace, $blind))->toBe([]);

    Features::disable($this->workspace, 'projects');
    expect(listFor($this->owner, $this->workspace)[0]['is_available'])->toBeFalse();
});

it('names a cost center only to who sees them, and while they are switched on', function () {
    Features::enable($this->workspace, 'cost_centers');
    $blind = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Planner', ['budgets.view', 'transactions.view', 'accounts.view']));
    $center = carOf($this->workspace);
    ($this->limit)(['scope_type' => 'cost_center', 'scope_id' => $center->id]);
    ($this->spend)(1300, ['lines' => [['category_id' => $this->food->id, 'cost_center_id' => $center->id]]]);
    expect(($this->plain)(listFor($this->owner, $this->workspace)[0]['title']))->toBe("The limit for {$center->name} is all used")
        ->and(toldTo($this->workspace, $blind))->toBe([]);

    Features::disable($this->workspace, 'cost_centers');
    expect(listFor($this->owner, $this->workspace)[0]['is_available'])->toBeFalse();
});

it('tells about last month, but not about what is long over', function () {
    ($this->limit)();
    goToMonth('2027-02');
    ($this->spend)(900, ['occurred_on' => '2026-12-31']);
    expect(Tenants::within($this->workspace, fn () => BudgetAlert::query()->count()))->toBe(1)->and(($this->says)())->toBe([]);
    ($this->spend)(900, ['occurred_on' => '2027-01-31']);
    expect(listFor($this->owner, $this->workspace))->toHaveCount(1)->and(listFor($this->owner, $this->workspace)[0]['target']['id'])->toBe('2027-01');
});

it('follows a new name, and forgets a limit that is gone', function () {
    $id = ($this->limit)();
    ($this->spend)(900);
    ($this->client)()->patchJson("/api/v1/categories/{$this->food->id}", ['name' => 'طعام'])->assertOk();
    expect(($this->says)()[0])->toBe("80% of the limit for \u{2068}طعام\u{2069} is used")->and(($this->says)(language: 'ar')[0])->toBe('استُخدم 80% من حد طعام');
    ($this->client)()->deleteJson("/api/v1/budgets/{$id}")->assertNoContent();
    expect(listFor($this->owner, $this->workspace)[0]['is_available'])->toBeFalse();
});

it('names the alert in the event', function () {
    Event::fake([BudgetThresholdReached::class]);
    ($this->limit)();
    ($this->spend)(900);
    $alert = Tenants::within($this->workspace, fn () => BudgetAlert::query()->firstOrFail());
    Event::assertDispatched(BudgetThresholdReached::class, fn (BudgetThresholdReached $event) => $event->alertId === $alert->id);
});
