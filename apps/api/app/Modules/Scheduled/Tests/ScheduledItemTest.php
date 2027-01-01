<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Scheduled\Models\ScheduledOccurrence;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    Carbon::setTestNow('2026-03-15 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    $this->owner = $this->workspace->owner;
    $this->account = Accounts::make($this->workspace, [], 1000000);
    $this->client = fn ($user = null, $workspace = null) => Tenants::as($this, $user ?? $this->owner, $workspace ?? $this->workspace)->withHeader('Idempotency-Key', uniqid());
    $this->entries = fn () => Tenants::within($this->workspace, fn () => Transaction::query()->orderBy('occurred_on')->orderBy('id')->get()
        ->map(fn (Transaction $entry) => [$entry->occurred_on, $entry->status, $entry->signedAmount()->amount])->all());
});

afterEach(function () {
    Transactions::assertBalanced($this->workspace);
    assertScheduleAddsUp($this->workspace);
});

it('adds a rent and writes its days 18 months ahead', function () {
    $category = categoryOf($this->workspace, 'Home');
    $contact = contactOf($this->workspace, 'Landlord');
    $answer = ($this->client)()->postJson('/api/v1/scheduled-items', repeating($this->account, ['category_id' => strtoupper($category->id), 'contact_id' => $contact->id,
        'schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-03-31']]))->assertCreated()->assertContract();

    expect($answer->json('data'))->toMatchArray([
        'kind' => 'recurring_expense', 'direction' => 'outflow', 'title' => 'Rent', 'amount_is_estimate' => false, 'next_on' => '2026-03-31',
        'posting_mode' => 'confirm', 'status' => 'active', 'visibility' => 'workspace', 'contact' => ['id' => $contact->id, 'name' => 'Landlord'],
        'can' => ['update' => true, 'pause' => true, 'resume' => false, 'settle_early' => false, 'delete' => true],
        'schedule' => ['frequency' => 'monthly', 'interval' => 1, 'starts_on' => '2026-03-31', 'ends_on' => null, 'total_occurrences' => null, 'last_on' => null, 'continues_on' => '2026-03-31'],
    ])->and($answer->json('data.category.id'))->toBe($category->id);

    $days = ($this->client)()->getJson('/api/v1/scheduled-occurrences?limit=100&filter[scheduled_item_id]='.$answer->json('data.id'))->assertOk()->assertContract()->json('data');
    expect($days)->toHaveCount(18)->and(array_column($days, 'due_on'))->toContain('2026-04-30', '2026-05-31', '2027-02-28', '2027-08-31')
        ->and($days[0])->toMatchArray(['status' => 'upcoming', 'transaction' => null, 'can' => ['confirm' => true, 'skip' => true, 'reopen' => false]])
        ->and(($this->entries)())->toBe([])
        ->and(logOf($this->workspace, $answer->json('data.id'))->pluck('action')->all())->toBe(['scheduled_item.created']);
});

it('records what is due today right after it is added', function (string $mode, string $status, int $balance) {
    $item = repeatingItem($this->workspace, $this->account, ['kind' => 'salary', 'title' => 'Salary', 'posting_mode' => $mode, 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-03-15']]);

    expect(($this->entries)())->toBe([['2026-03-15', $status, 500000]])->and(balanceOf($this->account))->toBe($balance)
        ->and($item->next_on)->toBe($mode === 'auto' ? '2026-04-15' : '2026-03-15');
})->with([['auto', 'posted', 1500000], ['confirm', 'pending', 1000000]]);

it('refuses what does not fit together', function (array $data, string $field) {
    $body = array_replace_recursive(repeating($this->account), $data);
    ($this->client)()->postJson('/api/v1/scheduled-items', $body)->assertValidationFailed([$field])->assertContract();
})->with([
    'no kind' => [['kind' => null], 'kind'],
    'an unknown kind' => [['kind' => 'lottery'], 'kind'],
    'a bill that changes, by itself' => [['kind' => 'variable_bill', 'posting_mode' => 'auto'], 'posting_mode'],
    'another currency' => [['amount' => ['currency' => 'USD']], 'amount'],
    'nothing' => [['amount' => ['amount' => 0]], 'amount'],
    'yesterday' => [['schedule' => ['starts_on' => '2026-03-14']], 'schedule.starts_on'],
    'in eleven years' => [['schedule' => ['starts_on' => '2037-03-16']], 'schedule.starts_on'],
    'an end before the start' => [['schedule' => ['ends_on' => '2026-03-31']], 'schedule.ends_on'],
    'two ends' => [['schedule' => ['ends_on' => '2027-03-31', 'total_occurrences' => 3]], 'schedule.ends_on'],
    'an end beyond the calendar' => [['schedule' => ['frequency' => 'yearly', 'total_occurrences' => 200]], 'schedule.total_occurrences'],
    'no interval' => [['schedule' => ['interval' => 0]], 'schedule.interval'],
    'an unknown field of the schedule' => [['schedule' => ['day' => 3]], 'schedule'],
    'an unknown account' => [['account_id' => '01jabcdefghjkmnpqrstvwxyz0'], 'account_id'],
    'an unknown category' => [['category_id' => '01jabcdefghjkmnpqrstvwxyz0'], 'category_id'],
    'an unknown contact' => [['contact_id' => '01jabcdefghjkmnpqrstvwxyz0'], 'contact_id'],
]);

it('refuses a category of the other kind and records of another workspace', function () {
    $income = categoryOf($this->workspace, 'Work', 'income');
    ($this->client)()->postJson('/api/v1/scheduled-items', repeating($this->account, ['category_id' => $income->id]))->assertValidationFailed(['category_id']);
    $other = Tenants::workspace();
    $theirs = ['account_id' => Accounts::make($other)->id, 'category_id' => categoryOf($other)->id, 'contact_id' => contactOf($other)->id];
    foreach ($theirs as $field => $id) {
        ($this->client)()->postJson('/api/v1/scheduled-items', repeating($this->account, [$field => $id]))->assertValidationFailed([$field]);
    }
});

it('shows the days before saving, and saving gives the same', function () {
    $schedule = ['frequency' => 'monthly', 'interval' => 2, 'starts_on' => '2026-03-31', 'total_occurrences' => 4];
    $preview = ($this->client)()->postJson('/api/v1/scheduled-items/preview', $schedule)->assertOk()->assertContract()->json('data');
    expect($preview)->toBe(['days' => ['2026-03-31', '2026-05-31', '2026-07-31', '2026-09-30'], 'count' => 4, 'last_on' => '2026-09-30', 'plan' => null]);
    $item = repeatingItem($this->workspace, $this->account, ['schedule' => $schedule]);
    expect(array_column(daysOf($this->workspace, $item, 99), 0))->toBe($preview['days']);

    ($this->client)()->postJson('/api/v1/scheduled-items/preview', ['frequency' => 'weekly', 'starts_on' => '2026-04-01'])->assertOk()->assertJsonCount(6, 'data.days')->assertJsonPath('data.count', null);
    ($this->client)()->postJson('/api/v1/scheduled-items/preview', ['frequency' => 'weekly', 'starts_on' => '2026-04-01', 'ends_on' => '2026-03-01'])->assertValidationFailed(['ends_on']);
    ($this->client)()->postJson('/api/v1/scheduled-items/preview', ['frequency' => 'hourly'])->assertValidationFailed(['frequency', 'starts_on']);
});

it('always has the next day, however far it is', function () {
    $item = repeatingItem($this->workspace, $this->account, ['schedule' => ['frequency' => 'yearly', 'interval' => 3, 'starts_on' => '2028-06-01']]);
    expect(daysOf($this->workspace, $item))->toBe([['2028-06-01', 'open', false]])->and($item->next_on)->toBe('2028-06-01');
    $first = occurrenceOf($this->workspace, $item, '2028-06-01');
    ($this->client)()->postJson("/api/v1/scheduled-occurrences/{$first->id}/skip")->assertOk();
    expect(array_column(daysOf($this->workspace, $item), 0))->toBe(['2028-06-01', '2031-06-01']);
});

it('changes what is not recorded yet and nothing else', function () {
    $item = repeatingItem($this->workspace, $this->account, ['posting_mode' => 'auto', 'schedule' => ['frequency' => 'weekly', 'starts_on' => '2026-03-15']]);
    ($this->client)()->patchJson("/api/v1/scheduled-items/{$item->id}", ['amount' => money(600000), 'title' => 'New rent', 'kind' => 'subscription'])->assertOk()->assertContract()
        ->assertJsonPath('data.amount.amount', 600000)->assertJsonPath('data.title', 'New rent')->assertJsonPath('data.kind', 'subscription');

    $planned = Tenants::within($this->workspace, fn () => ScheduledOccurrence::query()->orderBy('due_on')->limit(2)->get()->map(fn ($one) => $one->amount->amount)->all());
    expect($planned)->toBe([500000, 600000])->and(($this->entries)())->toBe([['2026-03-15', 'posted', -500000]])
        ->and(logOf($this->workspace, $item->id)->last()->changes)->toMatchArray(['title' => ['old' => 'Rent', 'new' => 'New rent']]);
    ($this->client)()->patchJson("/api/v1/scheduled-items/{$item->id}", ['kind' => 'salary'])->assertValidationFailed(['kind']);
    ($this->client)()->patchJson("/api/v1/scheduled-items/{$item->id}", ['kind' => 'variable_bill'])->assertValidationFailed(['posting_mode']);
    // Nothing is a change too.
    ($this->client)()->patchJson("/api/v1/scheduled-items/{$item->id}", [])->assertOk();
});

it('moves to an account in another currency only with an amount in it', function () {
    Rates::feed('2026-03-01', ['EGP' => '50']);
    $dollars = Accounts::make($this->workspace, ['currency' => 'USD'], 100000);
    $item = repeatingItem($this->workspace, $this->account);
    ($this->client)()->patchJson("/api/v1/scheduled-items/{$item->id}", ['account_id' => $dollars->id])->assertValidationFailed(['amount']);
    ($this->client)()->patchJson("/api/v1/scheduled-items/{$item->id}", ['account_id' => $dollars->id, 'amount' => money(1000, 'USD')])->assertOk()->assertJsonPath('data.account.id', $dollars->id);
    expect(occurrenceOf($this->workspace, $item, '2026-04-01')->amount->toArray())->toBe(['amount' => 1000, 'currency' => 'USD']);
});

it('puts a new schedule in the place of what was planned', function () {
    $item = repeatingItem($this->workspace, $this->account, ['schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-03-15']]);
    $change = fn (array $schedule) => ($this->client)()->patchJson("/api/v1/scheduled-items/{$item->id}", ['schedule' => $schedule]);

    // The one of today waits to be confirmed already.
    $change(['frequency' => 'weekly', 'starts_on' => '2026-03-15'])->assertValidationFailed(['schedule.starts_on'])->assertContract();
    $change(['frequency' => 'weekly', 'starts_on' => '2026-03-20', 'total_occurrences' => 2])->assertOk()
        ->assertJsonPath('data.schedule.last_on', '2026-03-27')->assertJsonPath('data.schedule.continues_on', '2026-03-20')->assertJsonPath('data.next_on', '2026-03-15');
    expect(daysOf($this->workspace, $item, 9))->toBe([['2026-03-15', 'open', true], ['2026-03-20', 'open', false], ['2026-03-27', 'open', false]]);

    // What was skipped ahead is planned again, and paid ahead stays.
    ($this->client)()->postJson('/api/v1/scheduled-occurrences/'.occurrenceOf($this->workspace, $item, '2026-03-27')->id.'/skip')->assertOk();
    $change(['frequency' => 'custom', 'interval' => 7, 'starts_on' => '2026-03-20'])->assertOk();
    expect(daysOf($this->workspace, $item)[2])->toBe(['2026-03-27', 'open', false]);
    ($this->client)()->postJson('/api/v1/scheduled-occurrences/'.occurrenceOf($this->workspace, $item, '2026-03-20')->id.'/confirm')->assertOk();
    $change(['frequency' => 'monthly', 'starts_on' => '2026-03-20'])->assertValidationFailed(['schedule.starts_on']);
    $change(['frequency' => 'monthly', 'starts_on' => '2026-03-21'])->assertOk();
});

it('keeps the day of the month when only the end changes', function () {
    Carbon::setTestNow('2026-03-31 10:00:00');
    $item = repeatingItem($this->workspace, $this->account, ['posting_mode' => 'auto', 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-03-31']]);
    $days = fn (int $first) => array_column(daysOf($this->workspace, $item, $first), 0);
    Carbon::setTestNow('2026-04-02 10:00:00');
    $may = occurrenceOf($this->workspace, $item, '2026-05-31');
    ($this->client)()->postJson("/api/v1/scheduled-occurrences/{$may->id}/skip")->assertOk();
    $change = fn (array $end) => ($this->client)()->patchJson("/api/v1/scheduled-items/{$item->id}", ['schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-03-31', ...$end]]);

    $change(['ends_on' => '2026-06-15'])->assertOk()->assertContract()->assertJsonPath('data.schedule.last_on', '2026-05-31');
    // The skipped one stays skipped, and April is not done again.
    expect(daysOf($this->workspace, $item, 9))->toBe([['2026-03-31', 'posted', true], ['2026-04-30', 'open', false], ['2026-05-31', 'skipped', false]]);
    $change(['total_occurrences' => 6])->assertOk()->assertJsonPath('data.schedule.last_on', '2026-08-31');
    expect($days(9))->toBe(['2026-03-31', '2026-04-30', '2026-05-31', '2026-06-30', '2026-07-31', '2026-08-31']);
    $change([])->assertOk();
    expect($days(8))->toHaveCount(8)->and($days(8)[7])->toBe('2026-10-31');

    // Over since April, and it goes on in June: May is not made up for.
    $change(['ends_on' => '2026-04-30'])->assertOk();
    Tenants::within($this->workspace, fn () => ScheduledOccurrence::query()->where('due_on', '2026-05-31')->exists()) ? $this->fail('May is still planned') : null;
    Carbon::setTestNow('2026-06-02 10:00:00');
    $change([])->assertOk();
    expect($days(3))->toBe(['2026-03-31', '2026-04-30', '2026-06-30']);
    // In the past only as it is.
    ($this->client)()->patchJson("/api/v1/scheduled-items/{$item->id}", ['schedule' => ['frequency' => 'weekly', 'starts_on' => '2026-03-31']])->assertValidationFailed(['schedule.starts_on']);
});

it('is completed after its last day and goes on when it gets more', function () {
    $item = repeatingItem($this->workspace, $this->account, ['posting_mode' => 'auto', 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-03-15', 'total_occurrences' => 1]]);
    expect($item->status)->toBe('completed')->and($item->next_on)->toBeNull();
    $entry = Tenants::within($this->workspace, fn () => Transaction::query()->sole());
    ($this->client)()->postJson("/api/v1/transactions/{$entry->id}/void", ['reason' => 'x'])->assertOk();
    expect(daysOf($this->workspace, $item))->toBe([['2026-03-15', 'open', false]])->and($item->refresh()->status)->toBe('active');
    ($this->client)()->patchJson("/api/v1/scheduled-items/{$item->id}", ['schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-05-01']])->assertOk()->assertJsonPath('data.status', 'active')->assertJsonPath('data.next_on', '2026-05-01');
});

it('pauses and goes on without what passed meanwhile', function () {
    $item = repeatingItem($this->workspace, $this->account, ['posting_mode' => 'auto', 'schedule' => ['frequency' => 'weekly', 'starts_on' => '2026-03-20']]);
    ($this->client)()->postJson("/api/v1/scheduled-items/{$item->id}/pause")->assertOk()->assertContract()->assertJsonPath('data.can.resume', true)->assertJsonPath('data.can.pause', false);
    ($this->client)()->postJson("/api/v1/scheduled-items/{$item->id}/pause")->assertApiError(409, 'scheduled_item_not_active');
    Carbon::setTestNow('2026-04-03 10:00:00');
    $this->artisan('scheduled:process', ['--all' => true])->assertSuccessful();
    expect(($this->entries)())->toBe([])->and(($this->client)()->getJson('/api/v1/scheduled-occurrences')->assertOk()->json('data'))->toBe([]);

    ($this->client)()->postJson("/api/v1/scheduled-items/{$item->id}/resume")->assertOk()->assertContract();
    // 20 and 27 March are gone, and today's is recorded.
    expect(daysOf($this->workspace, $item))->toBe([['2026-03-20', 'skipped', false], ['2026-03-27', 'skipped', false], ['2026-04-03', 'posted', true]]);
    ($this->client)()->postJson("/api/v1/scheduled-items/{$item->id}/resume")->assertApiError(409, 'scheduled_item_not_paused');
});

it('deletes it and keeps what was recorded', function () {
    $category = categoryOf($this->workspace, 'Home');
    $item = repeatingItem($this->workspace, $this->account, ['category_id' => $category->id, 'schedule' => ['frequency' => 'weekly', 'starts_on' => '2026-03-15']]);
    ($this->client)()->postJson('/api/v1/scheduled-occurrences/'.occurrenceOf($this->workspace, $item, '2026-03-15')->id.'/confirm')->assertOk();
    ($this->client)()->deleteJson("/api/v1/categories/{$category->id}")->assertApiError(409, 'category_in_use');
    Carbon::setTestNow('2026-03-22 10:00:00');
    $this->artisan('scheduled:process', ['--all' => true]);
    expect(array_column(($this->entries)(), 1))->toBe(['posted', 'pending']);

    ($this->client)()->deleteJson("/api/v1/scheduled-items/{$item->id}")->assertNoContent();
    expect(array_column(($this->entries)(), 1))->toBe(['posted', 'void'])->and(($this->client)()->getJson('/api/v1/scheduled-occurrences')->json('data'))->toBe([]);
    ($this->client)()->getJson("/api/v1/scheduled-items/{$item->id}")->assertNotFound();
    // Its transactions can still be changed.
    $entry = Tenants::within($this->workspace, fn () => Transaction::query()->posted()->sole());
    ($this->client)()->postJson("/api/v1/transactions/{$entry->id}/void", ['reason' => 'x'])->assertOk();
    Carbon::setTestNow('2026-05-22 10:00:00');
    $this->artisan('scheduled:process', ['--all' => true]);
    expect(array_column(($this->entries)(), 1))->toBe(['void', 'void']);
});

it('keeps an account and a contact from being deleted', function () {
    $contact = contactOf($this->workspace);
    repeatingItem($this->workspace, $this->account, ['contact_id' => $contact->id]);
    ($this->client)()->deleteJson("/api/v1/contacts/{$contact->id}")->assertApiError(409, 'contact_in_use');
    ($this->client)()->deleteJson("/api/v1/accounts/{$this->account->id}")->assertApiError(409, 'account_in_use');
});

it('lists what comes next first, with filters', function () {
    $rent = repeatingItem($this->workspace, $this->account);
    $salary = repeatingItem($this->workspace, $this->account, ['kind' => 'salary', 'title' => 'Salary', 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-03-27']]);
    $list = fn (string $query = '') => ($this->client)()->getJson('/api/v1/scheduled-items'.$query);
    expect($list()->assertOk()->assertContract()->json('data.*.id'))->toBe([$salary->id, $rent->id])
        ->and($list('?filter[direction]=outflow')->json('data.*.id'))->toBe([$rent->id])->and($list('?filter[status]=paused')->json('data'))->toBe([]);
    $first = $list('?limit=1');
    expect($list('?limit=1&cursor='.$first->json('meta.next_cursor'))->json('data.*.id'))->toBe([$rent->id]);
    $list('?filter[direction]=sideways')->assertValidationFailed(['filter.direction']);

    $days = fn (string $query) => ($this->client)()->getJson('/api/v1/scheduled-occurrences'.$query);
    expect($days('?filter[due_on][to]=2026-04-01')->assertContract()->json('data.*.due_on'))->toBe(['2026-03-27', '2026-04-01'])
        ->and($days('?filter[direction]=inflow&limit=1&sort=-due_on')->json('data.*.due_on'))->toBe(['2027-08-27'])
        ->and($days('?filter[status]=posted,skipped')->json('data'))->toBe([]);
    $days('?filter[status]=late')->assertValidationFailed(['filter.status']);
    $days('?cursor=nonsense')->assertStatus(422);
});

it('is only for members of the workspace, by their role', function () {
    $member = Tenants::member($this->workspace);
    $viewer = Tenants::member($this->workspace, Role::VIEWER);
    $admin = Tenants::member($this->workspace, Role::ADMIN);
    $stranger = Tenants::workspace();
    $item = repeatingItem($this->workspace, $this->account);
    $day = occurrenceOf($this->workspace, $item, '2026-04-01');
    $mine = repeatingItem($this->workspace, $this->account, ['title' => 'Gym'], by: $member);
    $writes = [
        ['PATCH', "scheduled-items/{$item->id}", ['title' => 'x']], ['POST', "scheduled-items/{$item->id}/pause", []], ['POST', "scheduled-items/{$item->id}/resume", []],
        ['DELETE', "scheduled-items/{$item->id}", []], ['POST', "scheduled-occurrences/{$day->id}/confirm", []], ['POST', "scheduled-occurrences/{$day->id}/skip", []],
        ['POST', "scheduled-occurrences/{$day->id}/reopen", []],
    ];
    foreach ($writes as [$method, $path, $body]) {
        foreach ([$member, $viewer] as $user) {
            ($this->client)($user)->json($method, "/api/v1/{$path}", $body)->assertApiError(403, 'forbidden');
        }
        ($this->client)($stranger->owner, $stranger)->json($method, "/api/v1/{$path}", $body)->assertNotFound();
    }
    ($this->client)($viewer)->postJson('/api/v1/scheduled-items', repeating($this->account))->assertApiError(403, 'forbidden');
    ($this->client)($viewer)->getJson("/api/v1/scheduled-items/{$item->id}")->assertOk()->assertJsonPath('data.can', ['update' => false, 'pause' => false, 'resume' => false, 'settle_early' => false, 'delete' => false]);
    ($this->client)($viewer)->getJson('/api/v1/scheduled-occurrences?limit=1')->assertOk()->assertJsonPath('data.0.can', ['confirm' => false, 'skip' => false, 'reopen' => false]);
    ($this->client)($stranger->owner, $stranger)->getJson("/api/v1/scheduled-items/{$item->id}")->assertNotFound();
    expect(($this->client)($stranger->owner, $stranger)->getJson('/api/v1/scheduled-items')->assertOk()->json('data'))->toBe([]);

    ($this->client)($member)->patchJson("/api/v1/scheduled-items/{$mine->id}", ['title' => 'Pool'])->assertOk();
    ($this->client)($admin)->patchJson("/api/v1/scheduled-items/{$mine->id}", ['title' => 'Gym'])->assertOk();
});

it('answers nothing while the module is off, and still follows the transactions', function () {
    $item = repeatingItem($this->workspace, $this->account, ['schedule' => ['frequency' => 'weekly', 'starts_on' => '2026-03-15']]);
    Features::disable($this->workspace, 'planning', 'forecast', 'calendar', 'scheduled');
    ($this->client)()->getJson('/api/v1/scheduled-items')->assertApiError(403, 'module_disabled');
    $entry = Tenants::within($this->workspace, fn () => Transaction::query()->sole());
    ($this->client)()->postJson("/api/v1/transactions/{$entry->id}/post")->assertOk();
    Carbon::setTestNow('2026-03-22 10:00:00');
    $this->artisan('scheduled:process', ['--all' => true]);
    expect(daysOf($this->workspace, $item, 2))->toBe([['2026-03-15', 'posted', true], ['2026-03-22', 'open', false]]);
});

it('takes the right to transactions to plan them, and to cancel what waits', function () {
    $role = fn (string ...$keys) => Tenants::member($this->workspace, Tenants::role($this->workspace, 'Role '.count($keys), ['accounts.view', 'transactions.view', 'scheduled.view', 'scheduled.create', 'scheduled.update', 'scheduled.delete', 'scheduled.manage', ...$keys]));
    $planner = $role();
    $item = repeatingItem($this->workspace, $this->account, ['schedule' => ['frequency' => 'weekly', 'starts_on' => '2026-03-15']]);
    ($this->client)($planner)->postJson('/api/v1/scheduled-items', repeating($this->account, ['posting_mode' => 'auto']))->assertApiError(403, 'forbidden');
    ($this->client)($planner)->patchJson("/api/v1/scheduled-items/{$item->id}", ['posting_mode' => 'auto'])->assertApiError(403, 'forbidden');
    ($this->client)($planner)->deleteJson("/api/v1/scheduled-items/{$item->id}")->assertApiError(403, 'forbidden');
    expect(($this->entries)())->toHaveCount(1);
    ($this->client)($role('transactions.delete', 'transactions.manage'))->deleteJson("/api/v1/scheduled-items/{$item->id}")->assertNoContent();
    expect(array_column(($this->entries)(), 1))->toBe(['void']);
});

it('has at most 500 that go on', function () {
    $item = repeatingItem($this->workspace, $this->account, ['schedule' => ['frequency' => 'yearly', 'starts_on' => '2026-04-01']]);
    $row = (array) DB::table('scheduled_items')->where('id', $item->id)->first();
    unset($row['next_sort']);
    DB::table('scheduled_items')->insert(array_map(fn (int $n) => [...$row, 'id' => strtolower((string) Str::ulid()), 'next_on' => null], range(1, 499)));
    ($this->client)()->postJson('/api/v1/scheduled-items', repeating($this->account))->assertApiError(409, 'scheduled_limit_reached')->assertContract();
    DB::table('scheduled_items')->where('id', '<>', $item->id)->delete();
});
