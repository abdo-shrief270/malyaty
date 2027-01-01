<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Scheduled\Actions\ProcessDueOccurrences;
use App\Modules\Scheduled\Events\ScheduledDue;
use App\Modules\Scheduled\Events\ScheduledPosted;
use App\Modules\Scheduled\Events\ScheduledTried;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Scheduled\Models\ScheduledOccurrence;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\PostingRule;
use App\Modules\Transactions\Support\PostingRules;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Random\Engine\Mt19937;
use Random\Randomizer;

require_once __DIR__.'/Helpers.php';

final class HoldEverythingBack implements PostingRule
{
    public function holdsBack(Transaction $transaction): bool
    {
        return true;
    }

    public function heldBack(Transaction $transaction): void {}
}

beforeEach(function () {
    Carbon::setTestNow('2026-03-15 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    $this->owner = $this->workspace->owner;
    $this->account = Accounts::make($this->workspace, [], 1000000);
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->owner, $this->workspace)->withHeader('Idempotency-Key', uniqid());
    $this->day = function (string $day) {
        Carbon::setTestNow($day.' 10:00:00');
        $this->artisan('scheduled:process', ['--all' => true])->assertSuccessful();
    };
    $this->entries = fn () => Tenants::within($this->workspace, fn () => Transaction::query()->orderBy('occurred_on')->orderBy('id')->get()
        ->map(fn (Transaction $entry) => [$entry->occurred_on, $entry->status, $entry->amount->amount])->all());
    $this->do = fn (ScheduledItem $item, string $day, string $what, array $body = [], $user = null) => ($this->client)($user)
        ->postJson('/api/v1/scheduled-occurrences/'.occurrenceOf($this->workspace, $item, $day)->id.'/'.$what, $body);
    $this->entry = fn (ScheduledItem $item, string $day) => occurrenceOf($this->workspace, $item, $day)->transaction_id;
});

afterEach(function () {
    Transactions::assertBalanced($this->workspace);
    assertScheduleAddsUp($this->workspace);
});

it('records on the day, once, and catches up on a day that was missed', function (string $mode, string $status) {
    $item = repeatingItem($this->workspace, $this->account, ['posting_mode' => $mode, 'schedule' => ['frequency' => 'weekly', 'starts_on' => '2026-03-20']]);
    ($this->day)('2026-03-19');
    expect(($this->entries)())->toBe([]);
    ($this->day)('2026-03-20');
    ($this->day)('2026-03-20');
    expect(($this->entries)())->toBe([['2026-03-20', $status, 500000]]);
    ($this->day)('2026-03-30');
    expect(($this->entries)())->toBe([['2026-03-20', $status, 500000], ['2026-03-27', $status, 500000]]);

    $entry = Tenants::within($this->workspace, fn () => Transaction::query()->orderBy('id')->firstOrFail());
    expect($entry->only(['type', 'source', 'description', 'created_by', 'scheduled_occurrence_id']))->toBe([
        'type' => 'expense', 'source' => 'scheduled', 'description' => 'Rent', 'created_by' => $this->owner->id, 'scheduled_occurrence_id' => occurrenceOf($this->workspace, $item, '2026-03-20')->id,
    ]);
})->with([['auto', 'posted'], ['confirm', 'pending']]);

it('leaves what is long past to a person', function () {
    $item = repeatingItem($this->workspace, $this->account, ['posting_mode' => 'auto', 'schedule' => ['frequency' => 'weekly', 'starts_on' => '2026-03-20']]);
    ($this->day)('2026-04-20');
    expect(array_column(($this->entries)(), 0))->toBe(['2026-04-17'])->and(array_column(daysOf($this->workspace, $item, 5), 1))->toBe(['open', 'open', 'open', 'open', 'posted']);
    ($this->do)($item, '2026-03-20', 'confirm')->assertOk()->assertContract()->assertJsonPath('data.transaction.occurred_on', '2026-03-20');
});

it('writes further days ahead as time goes on', function () {
    $item = repeatingItem($this->workspace, $this->account, ['posting_mode' => 'auto']);
    $last = fn () => collect(daysOf($this->workspace, $item, 99))->last()[0];
    expect($last())->toBe('2027-09-01');
    foreach (['2026-04-01', '2026-05-01', '2026-06-01'] as $day) {
        ($this->day)($day);
    }
    expect($last() >= '2027-11-01')->toBeTrue()->and(($this->entries)())->toHaveCount(3);
});

it('knows the day in the timezone of the workspace, also when the clock changes', function () {
    Queue::fake();
    $far = Tenants::workspace(attributes: ['timezone' => 'Pacific/Apia']);
    $run = function (string $utc): int {
        $before = Queue::pushedJobs() === [] ? 0 : count(Queue::pushedJobs(), COUNT_RECURSIVE);
        Carbon::setTestNow($utc);
        $this->artisan('scheduled:process')->assertSuccessful();

        return count(Queue::pushedJobs(), COUNT_RECURSIVE) - $before > 0 ? 1 : 0;
    };
    // 05:00 in Cairo before and after the change to summer time (24 April 2026), and in Apia (UTC+13).
    expect([$run('2026-04-23 03:05:00'), $run('2026-04-24 02:05:00'), $run('2026-04-24 03:05:00'), $run('2026-04-24 16:05:00')])->toBe([1, 1, 0, 1]);
});

it('confirms with what it really was', function () {
    $wallet = Accounts::make($this->workspace, ['name' => 'Wallet'], 1000000);
    $item = repeatingItem($this->workspace, $this->account, ['kind' => 'variable_bill', 'title' => 'Electricity', 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-03-15']]);
    expect(balanceOf($this->account))->toBe(1000000);
    ($this->do)($item, '2026-03-15', 'confirm', ['amount' => money(431250), 'account_id' => strtoupper($wallet->id), 'occurred_on' => '2026-03-14'])->assertOk()->assertContract()
        ->assertJsonPath('data.status', 'posted')->assertJsonPath('data.amount.amount', 500000)->assertJsonPath('data.can', ['confirm' => false, 'skip' => false, 'reopen' => false])
        ->assertJsonPath('data.transaction', ['id' => ($this->entry)($item, '2026-03-15'), 'status' => 'posted', 'account_id' => $wallet->id, 'amount' => money(431250), 'occurred_on' => '2026-03-14']);
    expect([balanceOf($this->account), balanceOf($wallet)])->toBe([1000000, 568750])->and(($this->entries)())->toHaveCount(1);
    ($this->do)($item, '2026-03-15', 'confirm')->assertApiError(409, 'occurrence_not_open')->assertContract();
    ($this->do)($item, '2026-03-15', 'skip')->assertApiError(409, 'occurrence_not_open');
});

it('is paid ahead of its day, today', function () {
    $item = repeatingItem($this->workspace, $this->account);
    ($this->do)($item, '2026-04-01', 'confirm', ['occurred_on' => '2026-03-16'])->assertValidationFailed(['occurred_on']);
    ($this->do)($item, '2026-04-01', 'confirm', ['amount' => money(5, 'USD')])->assertValidationFailed(['amount']);
    ($this->do)($item, '2026-04-01', 'confirm')->assertOk()->assertJsonPath('data.transaction.occurred_on', '2026-03-15');
    ($this->day)('2026-04-01');
    expect(($this->entries)())->toHaveCount(1)->and($item->refresh()->next_on)->toBe('2026-05-01');
});

it('skips one and brings it back', function () {
    $item = repeatingItem($this->workspace, $this->account, ['schedule' => ['frequency' => 'weekly', 'starts_on' => '2026-03-15']]);
    ($this->do)($item, '2026-03-15', 'skip')->assertOk()->assertContract()->assertJsonPath('data.status', 'skipped')->assertJsonPath('data.transaction', null)->assertJsonPath('data.can.reopen', true);
    expect(($this->entries)())->toBe([['2026-03-15', 'void', 500000]]);
    ($this->do)($item, '2026-03-15', 'reopen')->assertOk()->assertJsonPath('data.status', 'due');
    ($this->do)($item, '2026-03-15', 'reopen')->assertApiError(409, 'occurrence_not_skipped');
    // By itself nothing happens to it any more, and one that is still to come goes on as before.
    ($this->do)($item, '2026-03-22', 'skip')->assertOk();
    ($this->do)($item, '2026-03-22', 'reopen')->assertOk();
    ($this->day)('2026-03-22');
    expect(($this->entries)())->toBe([['2026-03-15', 'void', 500000], ['2026-03-22', 'pending', 500000]])
        ->and(logOf($this->workspace, $item->id)->pluck('action')->countBy()->all())->toBe(['scheduled_item.created' => 1, 'scheduled_item.occurrence_skipped' => 2, 'scheduled_item.occurrence_reopened' => 2]);
});

it('follows its transaction', function () {
    $item = repeatingItem($this->workspace, $this->account, ['schedule' => ['frequency' => 'weekly', 'starts_on' => '2026-03-15']]);
    $id = ($this->entry)($item, '2026-03-15');
    ($this->client)()->patchJson("/api/v1/transactions/{$id}", ['amount' => money(480000)])->assertOk();
    // Without an amount it is that of the transaction.
    ($this->do)($item, '2026-03-15', 'confirm')->assertOk()->assertJsonPath('data.transaction.amount.amount', 480000);
    ($this->client)()->postJson("/api/v1/transactions/{$id}/void", ['reason' => 'It bounced'])->assertOk();
    expect(daysOf($this->workspace, $item, 1))->toBe([['2026-03-15', 'open', false]])->and($item->refresh()->next_on)->toBe('2026-03-15');
    ($this->day)('2026-03-16');
    expect(($this->entries)())->toHaveCount(1);
    ($this->do)($item, '2026-03-15', 'confirm')->assertOk();

    // Many at once, in the bulk bar of the list.
    ($this->day)('2026-03-22');
    ($this->day)('2026-03-29');
    $ids = [($this->entry)($item, '2026-03-22'), ($this->entry)($item, '2026-03-29')];
    ($this->client)()->postJson('/api/v1/transactions/bulk', ['ids' => $ids, 'action' => 'post'])->assertOk();
    expect(array_column(daysOf($this->workspace, $item), 1))->toBe(['posted', 'posted', 'posted']);
    ($this->client)()->postJson('/api/v1/transactions/bulk', ['ids' => $ids, 'action' => 'void', 'reason' => 'x'])->assertOk();
    expect(array_column(daysOf($this->workspace, $item), 1))->toBe(['posted', 'open', 'open']);
});

it('skips a pending one that is voided at the transactions', function () {
    $item = repeatingItem($this->workspace, $this->account, ['schedule' => ['frequency' => 'weekly', 'starts_on' => '2026-03-15']]);
    ($this->client)()->postJson('/api/v1/transactions/'.($this->entry)($item, '2026-03-15').'/void', ['reason' => 'x'])->assertOk();
    expect(daysOf($this->workspace, $item, 1))->toBe([['2026-03-15', 'skipped', false]]);
});

it('waits when a rule holds it back', function () {
    app(PostingRules::class)->register('approvals', HoldEverythingBack::class);
    $item = repeatingItem($this->workspace, $this->account, ['posting_mode' => 'auto', 'schedule' => ['frequency' => 'weekly', 'starts_on' => '2026-03-15']]);
    expect(daysOf($this->workspace, $item, 1))->toBe([['2026-03-15', 'open', true]]);
    ($this->do)($item, '2026-03-15', 'confirm')->assertOk()->assertJsonPath('data.status', 'due')->assertJsonPath('data.transaction.status', 'pending');
});

it('says nothing of a try when somebody recorded it meanwhile', function () {
    $item = repeatingItem($this->workspace, $this->account, ['posting_mode' => 'confirm', 'schedule' => ['frequency' => 'weekly', 'starts_on' => '2026-03-20']]);
    $occurrence = occurrenceOf($this->workspace, $item, '2026-03-20');
    Event::fake([ScheduledTried::class]);
    $fails = fn () => Tenants::within($this->workspace, fn () => (fn () => $this->note($occurrence->id, 'other', '2026-03-20'))->call(app(ProcessDueOccurrences::class)));
    $fails();
    Event::assertDispatchedTimes(ScheduledTried::class, 1);
    ($this->do)($item, '2026-03-20', 'confirm')->assertOk();
    $fails();
    Event::assertDispatchedTimes(ScheduledTried::class, 1);
});

it('says why it could not record one, tries again, and stops nothing else', function () {
    $closed = Accounts::make($this->workspace, ['name' => 'Closed']);
    $bad = repeatingItem($this->workspace, $closed, ['posting_mode' => 'auto', 'schedule' => ['frequency' => 'weekly', 'starts_on' => '2026-03-20']]);
    $dollars = Accounts::make($this->workspace, ['currency' => 'USD'], 100);
    $noRate = repeatingItem($this->workspace, $dollars, ['amount' => money(100, 'USD'), 'posting_mode' => 'auto', 'schedule' => ['frequency' => 'weekly', 'starts_on' => '2026-03-20']]);
    $good = repeatingItem($this->workspace, $this->account, ['posting_mode' => 'auto', 'schedule' => ['frequency' => 'weekly', 'starts_on' => '2026-03-20']]);
    ($this->client)()->postJson("/api/v1/accounts/{$closed->id}/archive")->assertOk();
    ($this->day)('2026-03-20');
    $problem = fn (ScheduledItem $item) => occurrenceOf($this->workspace, $item, '2026-03-20')->problem;
    expect([$problem($bad), $problem($noRate), $problem($good)])->toBe(['account_archived', 'rate_missing', null])->and(($this->entries)())->toHaveCount(1);
    ($this->client)()->getJson('/api/v1/scheduled-occurrences?filter[status]=open&limit=2')->assertOk()->assertContract();

    ($this->client)()->patchJson("/api/v1/accounts/{$closed->id}", ['is_archived' => false])->assertOk();
    ($this->day)('2026-03-21');
    expect($problem($bad))->toBeNull()->and(daysOf($this->workspace, $bad, 1))->toBe([['2026-03-20', 'posted', true]]);
    // A change of the item tries at once.
    ($this->client)()->patchJson("/api/v1/scheduled-items/{$noRate->id}", ['account_id' => $this->account->id, 'amount' => money(100)])->assertOk();
    expect(daysOf($this->workspace, $noRate, 1))->toBe([['2026-03-20', 'posted', true]]);
});

it('plans with the price of today what opens again', function () {
    $item = repeatingItem($this->workspace, $this->account, ['posting_mode' => 'auto', 'schedule' => ['frequency' => 'weekly', 'starts_on' => '2026-03-20']]);
    ($this->do)($item, '2026-03-20', 'confirm')->assertOk();
    ($this->do)($item, '2026-03-27', 'skip')->assertOk();
    ($this->client)()->patchJson("/api/v1/scheduled-items/{$item->id}", ['amount' => money(600000)])->assertOk();
    ($this->do)($item, '2026-03-27', 'reopen')->assertOk()->assertJsonPath('data.amount.amount', 600000);
    ($this->client)()->postJson('/api/v1/transactions/'.($this->entry)($item, '2026-03-20').'/void', ['reason' => 'x'])->assertOk();
    // Paid ahead and taken back: it is recorded on its day, as planned.
    ($this->day)('2026-03-27');
    expect(occurrenceOf($this->workspace, $item, '2026-03-20')->amount->amount)->toBe(600000)->and(($this->entries)())->toHaveCount(3);
});

it('keeps what was recorded while it was private when it moves to a shared account', function () {
    $member = Tenants::member($this->workspace);
    $secret = Accounts::make($this->workspace, ['visibility' => 'private'], 1000000, as: $member);
    $item = repeatingItem($this->workspace, $secret, ['title' => 'Secret', 'amount' => money(777), 'schedule' => ['frequency' => 'weekly', 'starts_on' => '2026-03-15']], by: $member);
    ($this->client)($member)->patchJson('/api/v1/transactions/'.($this->entry)($item, '2026-03-15'), ['account_id' => $this->account->id, 'description' => 'Household'])->assertOk();
    ($this->do)($item, '2026-03-22', 'confirm', user: $member)->assertOk();
    ($this->client)($member)->patchJson("/api/v1/scheduled-items/{$item->id}", ['account_id' => $this->account->id, 'amount' => money(100), 'title' => 'Shared'])->assertOk();

    $days = fn ($user) => ($this->client)($user)->getJson("/api/v1/scheduled-occurrences?filter[scheduled_item_id]={$item->id}&limit=3")->assertOk()->json('data.*.due_on');
    expect($days($this->owner))->toBe(['2026-03-29', '2026-04-05', '2026-04-12'])->and($days($member))->toBe(['2026-03-15', '2026-03-22', '2026-03-29']);
    $hidden = occurrenceOf($this->workspace, $item, '2026-03-15');
    ($this->client)()->postJson("/api/v1/scheduled-occurrences/{$hidden->id}/skip")->assertNotFound();

    // Nor does what is cancelled with an item say what it was called.
    ($this->client)($member)->deleteJson("/api/v1/scheduled-items/{$item->id}")->assertNoContent();
    expect(Tenants::within($this->workspace, fn () => Transaction::query()->findOrFail($hidden->transaction_id)->void_reason))->not->toContain('Shared')->not->toContain('Secret');
});

it('goes on for the workspace when who made it has left, but not in their private account', function () {
    $member = Tenants::member($this->workspace);
    $secret = Accounts::make($this->workspace, ['visibility' => 'private'], as: $member);
    $data = ['posting_mode' => 'auto', 'schedule' => ['frequency' => 'weekly', 'starts_on' => '2026-03-20']];
    $shared = repeatingItem($this->workspace, $this->account, $data, by: $member);
    $private = repeatingItem($this->workspace, $secret, $data, by: $member);
    Tenants::within($this->workspace, fn () => WorkspaceMember::query()->where('user_id', $member->id)->update(['status' => WorkspaceMember::SUSPENDED]));
    ($this->day)('2026-03-20');
    expect(daysOf($this->workspace, $shared, 1)[0][1])->toBe('posted')->and(occurrenceOf($this->workspace, $private, '2026-03-20')->problem)->toBe('member_left')
        ->and(Tenants::within($this->workspace, fn () => Transaction::query()->sole()->created_by))->toBeNull();
});

it('raises its events once', function () {
    Event::fake([ScheduledDue::class, ScheduledPosted::class]);
    $item = repeatingItem($this->workspace, $this->account, ['schedule' => ['frequency' => 'weekly', 'starts_on' => '2026-03-20']]);
    ($this->day)('2026-03-20');
    ($this->day)('2026-03-21');
    Event::assertDispatchedTimes(ScheduledDue::class, 1);
    Event::assertNotDispatched(ScheduledPosted::class);
    ($this->do)($item, '2026-03-20', 'confirm')->assertOk();
    Event::assertDispatched(ScheduledPosted::class, fn (ScheduledPosted $event) => $event->occurrenceId === occurrenceOf($this->workspace, $item, '2026-03-20')->id);
});

it('keeps what is private to its owner', function () {
    $member = Tenants::member($this->workspace);
    $secret = Accounts::make($this->workspace, ['visibility' => 'private', 'name' => 'Secret'], 1000000, as: $member);
    $item = repeatingItem($this->workspace, $secret, ['title' => 'Secret rent', 'schedule' => ['frequency' => 'weekly', 'starts_on' => '2026-03-15']], by: $member);
    $day = occurrenceOf($this->workspace, $item, '2026-03-15');
    expect($item->only(['visibility', 'owner_user_id']))->toBe(['visibility' => 'private', 'owner_user_id' => $member->id])
        ->and(logOf($this->workspace, $item->id)->pluck('private_to')->unique()->all())->toBe([$member->id]);

    foreach (everybodyElse($this->workspace) as $user) {
        expect(($this->client)($user)->getJson('/api/v1/scheduled-items')->assertOk()->json('data'))->toBe([])
            ->and(($this->client)($user)->getJson('/api/v1/scheduled-occurrences')->assertOk()->json('data'))->toBe([])
            ->and(($this->client)($user)->getJson('/api/v1/scheduled-occurrences?filter[scheduled_item_id]='.$item->id)->assertOk()->json('data'))->toBe([])
            ->and(($this->client)($user)->getJson('/api/v1/dashboard?keys=upcoming')->assertOk()->json('widgets.0.data'))->toBe(['occurrences' => [], 'count' => 0]);
        ($this->client)($user)->getJson("/api/v1/scheduled-items/{$item->id}")->assertNotFound();
        ($this->client)($user)->deleteJson("/api/v1/scheduled-items/{$item->id}")->assertNotFound();
        ($this->client)($user)->postJson("/api/v1/scheduled-occurrences/{$day->id}/confirm")->assertNotFound();
        ($this->client)($user)->postJson('/api/v1/scheduled-items', repeating($secret))->assertValidationFailed(['account_id']);
    }
    ($this->client)($member)->getJson('/api/v1/dashboard?keys=upcoming')->assertOk()->assertContract()->assertJsonPath('widgets.0.data.occurrences.0.item.title', 'Secret rent')->assertJsonPath('widgets.0.data.count', 5);
    ($this->client)($member)->postJson("/api/v1/scheduled-occurrences/{$day->id}/confirm")->assertOk();
});

it('is hidden and shared with its account', function () {
    $member = Tenants::member($this->workspace);
    $account = Accounts::make($this->workspace, [], as: $member);
    $theirs = repeatingItem($this->workspace, $account, ['title' => 'By the owner']);
    ($this->client)($member)->patchJson("/api/v1/accounts/{$account->id}", ['visibility' => 'private'])->assertOk();
    ($this->client)()->getJson("/api/v1/scheduled-items/{$theirs->id}")->assertNotFound();
    // It belongs to the owner of the account now, whoever made it.
    ($this->client)($member)->patchJson("/api/v1/scheduled-items/{$theirs->id}", ['title' => 'Mine'])->assertOk()->assertJsonPath('data.visibility', 'private');
    ($this->client)($member)->patchJson("/api/v1/accounts/{$account->id}", ['visibility' => 'workspace'])->assertOk();
    ($this->client)()->getJson("/api/v1/scheduled-items/{$theirs->id}")->assertOk();
});

it('moves between shared and private accounts without telling the others', function () {
    $member = Tenants::member($this->workspace);
    $secret = Accounts::make($this->workspace, ['visibility' => 'private'], as: $member);
    $item = repeatingItem($this->workspace, $secret, ['title' => 'Secret name'], by: $member);
    ($this->client)($member)->patchJson("/api/v1/scheduled-items/{$item->id}", ['account_id' => $this->account->id, 'title' => 'Shared name'])->assertOk()->assertJsonPath('data.visibility', 'workspace');
    $public = logOf($this->workspace, $item->id)->whereNull('private_to');
    expect($public->pluck('action')->all())->toBe(['scheduled_item.visibility_changed'])->and(json_encode($public->all()))->not->toContain($secret->id)->not->toContain('Secret name');

    // Only who made it takes it away from the others.
    $own = Accounts::make($this->workspace, ['visibility' => 'private'], as: $this->owner);
    ($this->client)()->patchJson("/api/v1/scheduled-items/{$item->id}", ['account_id' => $own->id])->assertApiError(403, 'forbidden');
    ($this->client)($member)->patchJson("/api/v1/scheduled-items/{$item->id}", ['account_id' => $secret->id])->assertOk()->assertJsonPath('data.visibility', 'private');
});

it('says only that there is a transaction when it is in an account the reader does not see', function () {
    $member = Tenants::member($this->workspace);
    $secret = Accounts::make($this->workspace, ['visibility' => 'private'], 1000000, as: $member);
    $item = repeatingItem($this->workspace, $this->account, ['schedule' => ['frequency' => 'weekly', 'starts_on' => '2026-03-15']], by: $member);
    // One is paid from it, another waits in it.
    ($this->do)($item, '2026-03-15', 'confirm', ['account_id' => $secret->id], $member)->assertOk()->assertJsonPath('data.transaction.account_id', $secret->id);
    ($this->day)('2026-03-22');
    ($this->client)($member)->patchJson('/api/v1/transactions/'.($this->entry)($item, '2026-03-22'), ['account_id' => $secret->id])->assertOk();

    $answer = ($this->client)()->getJson('/api/v1/scheduled-occurrences?limit=2')->assertOk()->assertContract();
    expect($answer->json('data.*.status'))->toBe(['posted', 'due'])->and($answer->json('data.*.transaction'))->toBe([null, null])->and($answer->json('data.*.transaction_is_hidden'))->toBe([true, true])
        ->and($answer->json('data.1.can'))->toBe(['confirm' => false, 'skip' => false, 'reopen' => false])->and($answer->getContent())->not->toContain($secret->id);
    ($this->do)($item, '2026-03-22', 'confirm')->assertApiError(403, 'forbidden');
    ($this->do)($item, '2026-03-22', 'skip')->assertApiError(403, 'forbidden');
    // The item can be deleted all the same. What waits in the private account stays there for its owner.
    ($this->client)()->deleteJson("/api/v1/scheduled-items/{$item->id}")->assertNoContent();
    ($this->client)($member)->postJson('/api/v1/transactions/'.Tenants::within($this->workspace, fn () => Transaction::query()->where('status', 'pending')->sole()->id).'/post')->assertOk();
});

it('shows what is coming on the home page', function () {
    $item = repeatingItem($this->workspace, $this->account, ['schedule' => ['frequency' => 'weekly', 'starts_on' => '2026-03-15']]);
    ($this->day)('2026-03-16');
    $data = ($this->client)()->getJson('/api/v1/dashboard?keys=upcoming')->assertOk()->assertContract()->json('widgets.0.data');
    expect($data['count'])->toBe(5)->and(array_column($data['occurrences'], 'status'))->toBe(['overdue', 'upcoming', 'upcoming', 'upcoming', 'upcoming'])
        ->and(array_column($data['occurrences'], 'due_on')[0])->toBe('2026-03-15')->and($item->id)->toBe($data['occurrences'][0]['item']['id']);
});

it('holds together whatever people and days do', function (int $seed) {
    $random = new Randomizer(new Mt19937($seed));
    $pick = fn (array $from) => $from[$random->getInt(0, count($from) - 1)];
    $day = Carbon::parse('2026-03-15');
    $items = [];
    for ($step = 0; $step < 70; $step++) {
        $schedule = fn () => ['frequency' => $pick(['weekly', 'custom', 'monthly']), 'interval' => $random->getInt(1, 3), 'starts_on' => $day->copy()->addDays($random->getInt(0, 6))->toDateString(),
            ...$pick([[], [], ['total_occurrences' => $random->getInt(1, 6)], ['ends_on' => $day->copy()->addDays($random->getInt(6, 60))->toDateString()]])];
        if ($items === [] || $random->getInt(0, 9) === 0) {
            $items[] = repeatingItem($this->workspace, $this->account, ['kind' => $pick(['salary', 'subscription']), 'posting_mode' => $pick(['auto', 'confirm']), 'schedule' => $schedule()]);
        }
        if ($random->getInt(0, 11) === 0) {
            $parts = ['posting_mode' => $pick(['auto', 'confirm']), 'schedule' => ['frequency' => $pick(['weekly', 'custom']), 'interval' => $random->getInt(1, 4), 'starts_on' => $day->copy()->addDays($random->getInt(0, 6))->toDateString(), 'total_occurrences' => $random->getInt(2, 7)]];
            $made = ($this->client)()->postJson('/api/v1/scheduled-items', $pick([borrowed($this->account, $parts), repeating($this->account, ['kind' => 'installment', ...$parts]), repeating($this->account, ['kind' => 'gameya', 'turn' => 2, ...$parts])]))->assertCreated();
            $items[] = Tenants::within($this->workspace, fn () => ScheduledItem::query()->findOrFail($made->json('data.id')));
        }
        $item = $pick($items);
        $one = Tenants::within($this->workspace, fn () => ScheduledOccurrence::query()->where('scheduled_item_id', $item->id)->where('due_on', '<=', $day->copy()->addDays(20)->toDateString())->inRandomOrder($step)->first());
        $path = "/api/v1/scheduled-occurrences/{$one?->id}";
        $answer = match ($random->getInt(0, 11)) {
            0, 1, 2, 3 => ($this->day)($day->addDays($random->getInt(1, 9))->toDateString()),
            4 => ($this->client)()->postJson("{$path}/confirm", $pick([[], ['amount' => money($random->getInt(1, 900000))]])),
            5 => ($this->client)()->postJson("{$path}/skip"),
            6 => ($this->client)()->postJson("{$path}/reopen"),
            7 => ($this->client)()->postJson("/api/v1/transactions/{$one?->transaction_id}/".$pick(['void', 'post']), ['reason' => 'x']),
            8 => ($this->client)()->postJson("/api/v1/scheduled-items/{$item->id}/".$pick(['pause', 'resume'])),
            9 => ($this->client)()->patchJson("/api/v1/scheduled-items/{$item->id}", $pick([['amount' => money($random->getInt(1, 900000))], ['schedule' => $schedule()], ['paid_before' => $random->getInt(0, 3)]])),
            11 => ($this->client)()->postJson("/api/v1/scheduled-items/{$item->id}/early-settle", $pick([[], ['amount' => money($random->getInt(1, 900000))]])),
            10 => $random->getInt(0, 3) === 0 ? ($this->client)()->deleteJson("/api/v1/scheduled-items/{$item->id}") : null,
        };
        expect($answer?->status() ?? 200)->toBeLessThan(500);
        assertScheduleAddsUp($this->workspace);
    }
})->with([1, 2, 3, 4]);
