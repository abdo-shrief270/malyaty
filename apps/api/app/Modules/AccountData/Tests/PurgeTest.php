<?php

use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Admin\Actions\ChangeUserNote;
use App\Modules\Admin\Actions\CloseWorkspace;
use App\Modules\Admin\Actions\GiveAllowance;
use App\Modules\Admin\Actions\RestoreUser;
use App\Modules\Admin\Actions\RestoreWorkspace;
use App\Modules\Admin\Actions\RevokeUserDevice;
use App\Modules\Admin\Actions\SuspendUser;
use App\Modules\Admin\Models\Impersonation;
use App\Modules\Admin\Support\AdminAudit;
use App\Modules\Ai\Testing\FakeClaude;
use App\Modules\Announcements\Actions\NoteAnnouncement;
use App\Modules\Announcements\Models\Announcement;
use App\Modules\Auth\Models\User;
use App\Modules\Budgets\Models\BudgetAlert;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Feedback\Actions\AnswerFeedback;
use App\Modules\Feedback\Actions\SendFeedback;
use App\Modules\Feedback\Actions\UpdateFeedback;
use App\Modules\Feedback\Actions\VoteForIdea;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Notifications\Models\Notification as StoredNotification;
use App\Modules\Notifications\Models\PushDevice;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/../../Branches/Tests/Helpers.php';
require_once __DIR__.'/../../CreditCards/Tests/Helpers.php';
require_once __DIR__.'/../../Budgets/Tests/Helpers.php';
require_once __DIR__.'/../../CostCenters/Tests/Helpers.php';
require_once __DIR__.'/../../Departments/Tests/Helpers.php';
require_once __DIR__.'/../../Goals/Tests/Helpers.php';
require_once __DIR__.'/../../Invoicing/Tests/Helpers.php';
require_once __DIR__.'/../../Scheduled/Tests/Helpers.php';
require_once __DIR__.'/../../SharedExpenses/Tests/Helpers.php';
require_once __DIR__.'/../../Zakat/Tests/Helpers.php';

beforeEach(function () {
    Storage::fake('local');
    Notification::fake();
});

/** Every row of every table that says this somewhere, as `table: count`. */
function mentions(string $needle): array
{
    return app(WorkspaceContext::class)->withoutTenancy(function () use ($needle): array {
        $found = [];
        foreach (DB::table('information_schema.tables')->where('table_schema', 'public')->where('table_type', 'BASE TABLE')->pluck('table_name') as $table) {
            $count = DB::table($table)->whereRaw("position(? in \"{$table}\"::text) > 0", [$needle])->count();
            if ($count > 0) {
                $found[$table] = $count;
            }
        }

        return $found;
    });
}

function deleteAccountOf(User $user): void
{
    signedInBrowser($user);
    fresh()->deleteJson('/api/v1/me', ['password' => 'password'])->assertNoContent();
    asSomebodyNew();
}

it('removes a closed workspace with everything in it after thirty days, and nothing of another', function () {
    $workspace = Tenants::workspace(null, ['name' => 'Closed one']);
    $other = Tenants::workspace();
    Tenants::member($workspace);
    Tenants::role($workspace, 'Book keeper', ['tenancy.view']);
    $claude = FakeClaude::install($workspace->owner);
    $claude->says('Hello');
    Tenants::as($this, $workspace->owner, $workspace)->postJson('/api/v1/assistant/conversations', ['text' => 'Hi'])->assertCreated();
    foreach ([$workspace, $other] as $one) {
        $account = Accounts::make($one);
        $entry = Transactions::expense($one, $account, 4500, ['lines' => [['category_id' => someCategory($one)->id]]]);
        Transactions::transfer($one, $account, Accounts::make($one), 100);
        halfPaidDue($one, $account, $one->owner);
        receiptOn($this, $one, $one->owner, $entry);
        loanOf($one, contactOf($one), $account);
        splitOf($one, $account, contactOf($one));
        Features::enable($one, 'projects', 'invoicing', 'time_tracking', 'budgets', 'goals', 'credit_cards', 'cost_centers');
        rewardOn($one, cardOf($one, account: ['opening_on' => '2020-01-01']));
        Tenants::as($this, $one->owner, $one)->postJson('/api/v1/scheduled-items', borrowed($account, ['schedule' => ['frequency' => 'monthly', 'starts_on' => now()->addDay()->toDateString(), 'total_occurrences' => 3]]))->assertCreated();
        putAside($one, goalOf($one), 5, Transactions::income($one, $account, 5));
        plansOf($this, $one, $one->owner);
        planBy($one, 'envelope');
        Tenants::as($this, $one->owner, $one)->putJson('/api/v1/envelopes', ['envelopes' => [['category_id' => someCategory($one)->id, 'amount' => money(1)]]])->assertOk();
        planBy($one, 'category_limit');
        Tenants::as($this, $one->owner, $one)->putJson('/api/v1/budgets/category-limits', ['limits' => [['category_id' => someCategory($one)->id, 'amount' => money(1)]]])->assertOk();
        Transactions::expense($one, $account, 5, ['lines' => [['category_id' => someCategory($one)->id]]]);
        Features::enable($one, 'holdings', 'zakat');
        holdingOf($one, ['type' => 'certificate', 'return_rate' => '12', 'payout_frequency' => 'monthly', 'matures_on' => '2040-01-01', 'payout_account_id' => $account->id]);
        zakatPaid($one, $one->owner, $account, 5);
        reminderOf($one, $car = carOf($one));
        Tenants::as($this, $one->owner, $one)->postJson('/api/v1/reports/export', ['report' => 'custom', 'format' => 'csv', 'show' => 'spending', 'by' => 'category'])->assertStatus(202);
        fuelLogOf($one, $car, ['amount' => Money::of(5, 'EGP'), 'account_id' => $account->id]);
        $project = projectOf($one);
        invoiceOf($one, ['project_id' => $project->id, 'items' => [['description' => 'x', 'milestone_id' => milestoneOf($one, $project)->id], ['description' => 'x', 'time_entry_ids' => [timeOf($one, $project)->id], 'unit_amount' => Money::of(5, 'EGP')]]], isIssued: true);
    }
    Storage::disk('local')->assertExists("attachments/{$workspace->id}/reports");
    asSomebodyNew();
    Tenants::as($this, $workspace->owner, $workspace)->deleteJson("/api/v1/workspaces/{$workspace->id}")->assertNoContent();

    $this->travel(29)->days();
    $this->artisan('account:purge')->assertSuccessful();
    expect(Workspace::withTrashed()->find($workspace->id))->not->toBeNull();

    $this->travel(2)->days();
    $this->artisan('account:purge', ['--dry-run' => true])->expectsOutputToContain('1 workspace(s)')->assertSuccessful();
    expect(mentions($workspace->id))->not->toBe([]);
    $this->artisan('account:purge')->assertSuccessful();

    expect(mentions($workspace->id))->toBe([])
        ->and(Storage::disk('local')->directories('attachments'))->toBe(["attachments/{$other->id}"])
        ->and(User::query()->whereKey($workspace->owner_id)->exists())->toBeTrue()
        ->and(DB::table('ai_jobs')->get(['workspace_id', 'cost_micros'])->map(fn (object $call) => (array) $call)->all())->toBe([['workspace_id' => null, 'cost_micros' => 1600]]);
    Transactions::assertBalanced($other);
    assertDuesAddUp($other);
});

it('takes the cards along with a private account', function () {
    $workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    $user = Tenants::member($workspace);
    $hidden = cardOf($workspace, owes: 5000, account: ['visibility' => 'private', 'opening_on' => '2020-01-01', 'name' => 'Unmistakable card'], as: $user);
    $shared = cardOf($workspace, owes: 5000, account: ['opening_on' => '2020-01-01'], as: $user);
    rewardOn($workspace, $hidden);
    rewardOn($workspace, $shared);
    $bank = Accounts::make($workspace, ['type' => 'bank'], 90000);
    // Its other side is everybody's, so the account stays without its name.
    Transactions::transfer($workspace, $bank, $hidden, 5000, as: $user);
    asSomebodyNew();
    deleteAccountOf($user);
    $this->travel(31)->days();
    $this->artisan('account:purge')->assertSuccessful();

    expect(mentions('Unmistakable'))->toBe([]);
    foreach (['credit_cards', 'card_statements', 'card_rewards'] as $table) {
        expect(Tenants::within($workspace, fn () => DB::table($table)->distinct()->pluck('account_id')->all()))->toBe([$shared->id]);
    }
    Transactions::assertBalanced($workspace);
});

it('leaves what support closed or suspended', function () {
    $workspace = Tenants::workspace();
    $admin = User::factory()->create()->forceFill(['super_admin_at' => now()]);
    $admin->save();
    app(CloseWorkspace::class)->handle($admin, $workspace, 'A reason');
    app(SuspendUser::class)->handle($admin, $workspace->owner, 'A reason');

    $this->travel(400)->days();
    $this->artisan('account:purge')->assertSuccessful();

    expect(Workspace::withTrashed()->find($workspace->id))->not->toBeNull()
        ->and(User::withTrashed()->find($workspace->owner_id)->purged_at)->toBeNull();
});

it('leaves nothing of a deleted account but the row its records point at', function () {
    $user = User::factory()->create(['name' => 'Karim Unmistakable', 'email' => 'karim@example.test', 'phone' => '+201234567890', 'locale' => 'en']);
    $own = Tenants::workspace($user, ['name' => 'Home of Karim Unmistakable']);
    $joined = Tenants::workspace();
    Tenants::member($joined, user: $user);
    $theirs = Tenants::workspace();
    // Asked to join, and never answered.
    Tenants::as($this, $theirs->owner, $theirs)->postJson('/api/v1/members/invite', ['email' => $user->email, 'role_id' => Role::system('member')->id])->assertCreated();
    $shared = Accounts::make($joined);
    $lunch = Transactions::expense($joined, $shared, 4500, ['description' => 'Lunch for everybody'], as: $user);
    receiptOn($this, $joined, $user, $lunch);
    plansOf($this, $joined, $user, 'Boat of Karim Unmistakable');
    Tenants::as($this, $user, $joined)->postJson('/api/v1/reports/export', ['report' => 'custom', 'format' => 'csv', 'show' => 'spending', 'by' => 'category'])->assertStatus(202);
    expect(Storage::disk('local')->allFiles("attachments/{$joined->id}/reports"))->toHaveCount(1);
    $claude = FakeClaude::install($user);
    $claude->says('Karim Unmistakable, you spent 45.');
    Tenants::as($this, $user, $joined)->postJson('/api/v1/assistant/conversations', ['text' => 'I am Karim Unmistakable'])->assertCreated();
    Tenants::as($this, $user, $joined)->putJson('/api/v1/notification-preferences', ['days_before' => 7])->assertOk();
    Tenants::within($joined, function () use ($user): void {
        StoredNotification::query()->create(['user_id' => $user->id, 'type' => 'due.soon', 'subject_type' => 'due', 'subject_id' => $user->id, 'data' => ['on' => '2027-01-01'], 'dedupe_key' => 'x']);
    });
    PushDevice::query()->create(['user_id' => $user->id, 'user_device_id' => $user->devices()->create(['platform' => 'web', 'name' => 'Chrome', 'last_seen_at' => now()])->id,
        'kind' => 'web', 'address' => 'https://web.push.apple.com/x', 'address_hash' => PushDevice::hash('x'), 'language' => 'en']);
    $claude->gives(['headline' => 'Karim Unmistakable, a calm month.', 'points' => [['tone' => 'plain', 'title' => 'Lunch', 'text' => 'You paid for lunch.', 'amount' => null]]]);
    Tenants::as($this, $user, $joined)->postJson('/api/v1/assistant/insights', ['month' => substr($lunch->occurred_on, 0, 7)])->assertOk()->assertJsonPath('data.status', 'done');
    expect(mentions('Karim Unmistakable'))->toHaveKeys(['assistant_conversations', 'assistant_messages', 'assistant_insights', 'forecast_scenarios', 'calendar_feeds']);
    app(ChangeUserNote::class)->handle($joined->owner, $user, 'Karim Unmistakable likes blue');
    asSomebodyNew();
    signedInBrowser($user);
    fresh()->postJson('/api/v1/me/data-export')->assertStatus(202);
    fresh()->postJson('/api/v1/auth/password/forgot', ['email' => $user->email]);

    deleteAccountOf($user);
    $this->travel(31)->days();
    $this->artisan('account:purge')->assertSuccessful();

    foreach (['Karim Unmistakable', 'karim@example.test', '+201234567890', $own->id] as $trace) {
        expect(mentions($trace))->toBe([], $trace);
    }
    $row = User::withTrashed()->find($user->id);
    expect($row->only(['name', 'email', 'phone', 'two_factor_secret', 'email_verified_at', 'purge_after']))->toBe([
        'name' => 'Deleted account', 'email' => "{$user->id}@deleted.invalid", 'phone' => null, 'two_factor_secret' => null, 'email_verified_at' => null, 'purge_after' => null,
    ])->and($row->purged_at)->not->toBeNull()->and($row->trashed())->toBeTrue()
        ->and(Storage::disk('local')->allFiles('exports'))->toBe([])
        ->and(Storage::disk('local')->allFiles("attachments/{$joined->id}/reports"))->toBe([])
        ->and(DB::table('exports')->count())->toBe(0)
        ->and(DB::table('user_devices')->where('user_id', $user->id)->exists())->toBeFalse()
        ->and(DB::table('notifications')->count() + DB::table('notification_preferences')->count() + DB::table('push_devices')->count())->toBe(0)
        ->and(DB::table('ai_consents')->count())->toBe(0)
        // What Claude cost stays in the bill, for the chat and for the look at the month, and points at nobody.
        ->and(DB::table('ai_jobs')->get()->map(fn (object $call) => [$call->user_id, $call->workspace_id, $call->cost_micros])->all())->toBe([[null, null, 1600], [null, null, 1600]]);

    // What they recorded for everybody is still there, by nobody in particular.
    Tenants::as($this, $joined->owner, $joined)->getJson("/api/v1/transactions/{$lunch->id}")->assertOk()
        ->assertJsonPath('data.description', 'Lunch for everybody')
        ->assertJsonPath('data.created_by.name', 'Deleted account');
    expect(DB::table('users')->where('id', $user->id)->exists())->toBeTrue();
    Transactions::assertBalanced($joined);

    // The address is free again, and the row is nobody support could bring back.
    asSomebodyNew();
    fresh()->postJson('/api/v1/auth/register', ['name' => 'New', 'email' => 'karim@example.test', 'password' => 'blue chair 77'])->assertCreated();
    $this->travel(1)->days();
    $this->artisan('account:purge')->assertSuccessful();
    expect(User::withTrashed()->find($user->id)->purged_at->equalTo($row->purged_at))->toBeTrue();
});

it('removes repeating items of a private account, and keeps the day of a shared one paid from it', function () {
    $this->travelTo('2026-03-15 10:00:00');
    $workspace = Tenants::workspace();
    $user = Tenants::member($workspace, Role::ADMIN);
    $mine = privateAccount($workspace, $user, 'Secret savings');
    $own = repeatingItem($workspace, $mine, ['title' => 'Secret subscription'], by: $user);
    $rent = repeatingItem($workspace, Accounts::make($workspace), ['title' => 'Rent of everybody', 'schedule' => ['frequency' => 'weekly', 'starts_on' => '2026-03-20']]);
    $first = occurrenceOf($workspace, $rent, '2026-03-20');
    Tenants::as($this, $user, $workspace)->postJson("/api/v1/scheduled-occurrences/{$first->id}/confirm", ['account_id' => $mine->id, 'occurred_on' => '2026-03-15'])->assertOk();

    // One waits to be confirmed, and one is of an item that is gone.
    $day = fn ($item, $on) => occurrenceOf($workspace, $item, $on);
    $water = repeatingItem($workspace, Accounts::make($workspace), ['title' => 'Water', 'schedule' => ['frequency' => 'weekly', 'starts_on' => '2026-03-15']], by: $user);
    $waiting = Tenants::as($this, $user, $workspace)->patchJson('/api/v1/transactions/'.$day($water, '2026-03-15')->transaction_id, ['account_id' => $mine->id])->assertOk()->json('data.id');
    $doctor = contactOf($workspace);
    Tenants::as($this, $user, $workspace)->patchJson('/api/v1/transactions/'.$day($rent, '2026-03-20')->transaction_id, ['contact_id' => $doctor->id])->assertOk();
    $gone = repeatingItem($workspace, Accounts::make($workspace), ['title' => 'Gone']);
    $paid = Tenants::as($this, $user, $workspace)->postJson('/api/v1/scheduled-occurrences/'.$day($gone, '2026-04-01')->id.'/confirm', ['account_id' => $mine->id])->assertOk()->json('data.transaction.id');
    Tenants::as($this, $workspace->owner, $workspace)->deleteJson("/api/v1/scheduled-items/{$gone->id}")->assertNoContent();

    asSomebodyNew();
    deleteAccountOf($user);
    $this->travel(31)->days();
    $this->artisan('account:purge')->assertSuccessful();

    expect(mentions('Secret'))->toBe([])->and(mentions($own->id))->toBe([])
        // Shared once, so everybody's log still says that it was there.
        ->and(DB::table('transactions')->whereIn('id', [$waiting, $paid])->count())->toBe(0)
        ->and(daysOf($workspace, $rent, 1))->toBe([['2026-03-20', 'posted', true]])
        ->and(daysOf($workspace, $water, 1))->toBe([['2026-03-15', 'open', false]]);
    Tenants::as($this, $workspace->owner, $workspace)->deleteJson("/api/v1/contacts/{$doctor->id}")->assertNoContent();
    Tenants::as($this, $workspace->owner, $workspace)->postJson('/api/v1/scheduled-occurrences/'.$day($water, '2026-03-15')->id.'/confirm')->assertOk();
    assertScheduleAddsUp($workspace);
    Transactions::assertBalanced($workspace);
});

it('removes private accounts in the workspace of others and keeps what was shared of them right', function () {
    $workspace = Tenants::workspace();
    $user = Tenants::member($workspace, user: User::factory()->create(['locale' => 'en']));
    $colleague = Tenants::member($workspace);
    $shared = Accounts::make($workspace, openingBalance: 10000);
    $unused = privateAccount($workspace, $user, 'Untouched secret');
    $mine = privateAccount($workspace, $user, 'Secret savings');
    $alsoMine = privateAccount($workspace, $user, 'Secret wallet');
    $theirs = privateAccount($workspace, $colleague, 'Colleague only');

    $gift = Transactions::expense($workspace, $mine, 700, ['description' => 'Secret gift', 'lines' => [['category_id' => someCategory($workspace)->id, 'note' => 'Secret note']]], as: $user);
    receiptOn($this, $workspace, $user, $gift, 'secret-receipt.pdf');
    Transactions::transfer($workspace, $mine, $alsoMine, 300, ['description' => 'Secret between mine'], as: $user);
    [, $in] = Transactions::transfer($workspace, $mine, $shared, 5000, ['description' => 'To the shared account'], as: $user);
    Transactions::expense($workspace, $theirs, 100, ['description' => 'Colleague expense'], as: $colleague);
    $due = halfPaidDue($workspace, $mine, $user);
    countedLess($workspace, $mine, $user, 'Secret count');
    $bytes = fn (): int => Tenants::within($workspace, fn () => (int) DB::table('usage_counters')->where('metric', 'storage_bytes')->value('value'));
    expect($bytes())->toBe(100);
    $before = Tenants::as($this, $workspace->owner, $workspace)->getJson("/api/v1/dues/{$due->id}")->assertOk()->json('data');
    $transferBefore = Tenants::as($this, $workspace->owner, $workspace)->getJson("/api/v1/transactions/{$in->id}")->assertOk()->json('data');

    asSomebodyNew();
    deleteAccountOf($user);
    $this->travel(31)->days();
    $this->artisan('account:purge')->assertSuccessful();

    foreach (['Secret', 'secret-receipt', 'From my own pocket', $gift->id, $unused->id, $alsoMine->id] as $trace) {
        expect(mentions($trace))->toBe([], $trace);
    }
    expect($bytes())->toBe(0)
        ->and(Storage::disk('local')->allFiles('attachments'))->toBe([]);

    // One account without a name holds the payment and the side of the transfer.
    $left = Tenants::within($workspace, fn () => Account::query()->where('owner_user_id', $user->id)->sole());
    expect($left->only(['name', 'institution', 'last_four']))->toBe(['name' => '-', 'institution' => null, 'last_four' => null])
        ->and(Tenants::within($workspace, fn () => Transaction::query()->where('account_id', $left->id)->get()->map(fn (Transaction $entry) => $entry->amount->amount)->sort()->values()->all()))->toBe([5000, 20000])
        ->and(Tenants::within($workspace, fn () => Transaction::query()->where('account_id', $left->id)->whereNotNull('description')->exists()))->toBeFalse();

    // The others see what they saw.
    expect(Tenants::as($this, $workspace->owner, $workspace)->getJson("/api/v1/dues/{$due->id}")->assertOk()->assertContract()->json('data'))->toBe($before)
        ->and(Tenants::as($this, $workspace->owner, $workspace)->getJson("/api/v1/transactions/{$in->id}")->assertOk()->assertContract()->json('data'))->toBe([...$transferBefore, 'created_by' => ['id' => $user->id, 'name' => 'Deleted account']]);
    Tenants::as($this, $workspace->owner, $workspace)->getJson("/api/v1/accounts/{$left->id}")->assertApiError(404, 'not_found');
    expect(Tenants::within($workspace, fn () => Account::query()->find($theirs->id)->name))->toBe('Colleague only');
    Transactions::assertBalanced($workspace);
    assertDuesAddUp($workspace);
    $this->artisan('transactions:check-balances')->assertSuccessful();
});

it('keeps the projects, the time and the invoices of a deleted account in the workspaces of others', function () {
    $workspace = Tenants::workspace();
    Features::enable($workspace, 'projects', 'invoicing', 'time_tracking');
    $user = Tenants::member($workspace, user: User::factory()->create(['name' => 'Karim Unmistakable', 'locale' => 'en']));
    $project = projectOf($workspace, by: $user);
    $time = timeOf($workspace, $project, by: $user);
    $invoice = invoiceOf($workspace, ['project_id' => $project->id], isIssued: true, by: $user);
    Tenants::as($this, $user, $workspace)->postJson("/api/v1/invoices/{$invoice->id}/pay", ['account_id' => privateAccount($workspace, $user)->id])->assertCreated();
    asSomebodyNew();
    deleteAccountOf($user);
    $this->travel(31)->days();
    $this->artisan('account:purge')->assertSuccessful();

    expect(mentions('Karim Unmistakable'))->toBe([]);
    $owner = Tenants::as($this, $workspace->owner, $workspace);
    $owner->getJson("/api/v1/invoices/{$invoice->id}")->assertOk()->assertContract()->assertJsonPath('data.status', 'paid')->assertJsonPath('data.created_by.name', 'Deleted account');
    $owner->getJson("/api/v1/time-entries/{$time->id}")->assertOk()->assertContract()->assertJsonPath('data.user.name', 'Deleted account');
    assertBillingAddsUp($workspace);
});

it('removes what a deleted account wrote to us, and leaves the ideas everybody sees', function () {
    $user = User::factory()->create();
    $workspace = Tenants::workspace();
    Tenants::member($workspace, user: $user);
    $admin = User::factory()->create()->forceFill(['super_admin_at' => now()]);
    $admin->save();
    $write = fn (User $by, string $title, string $kind = 'idea') => app(SendFeedback::class)->handle($by, ['kind' => $kind, 'title' => $title, 'page' => '/app', 'workspace_id' => $workspace->id], 'web', 'en');
    $private = $write($user, 'Only for the team', 'bug');
    $public = $write($user, 'One budget for two');
    $others = $write($workspace->owner, 'Of somebody else');
    foreach ([$private, $public, $others] as $item) {
        app(AnswerFeedback::class)->handle($admin, $item->id, 'Dear Unmistakable');
        app(UpdateFeedback::class)->handle($admin, $item->id, ['admin_note' => 'Unmistakable wrote again', 'is_public' => $item !== $private]);
    }
    foreach ([$public, $others] as $item) {
        app(VoteForIdea::class)->handle($user, $item->id, wants: true);
    }
    app(VoteForIdea::class)->handle($workspace->owner, $public->id, wants: true);

    deleteAccountOf($user);
    $this->travel(31)->days();
    $this->artisan('account:purge')->assertSuccessful();

    expect(mentions('Only for the team'))->toBe([])
        ->and(DB::table('feedback_items')->orderBy('id')->pluck('id')->all())->toBe([$public->id, $others->id])
        ->and($public->refresh()->only(['title', 'user_id', 'workspace_id', 'page', 'answer', 'answered_at', 'admin_note']))
        ->toBe(['title' => 'One budget for two', 'user_id' => null, 'workspace_id' => null, 'page' => null, 'answer' => null, 'answered_at' => null, 'admin_note' => null])
        ->and($others->refresh()->answer)->toBe('Dear Unmistakable')
        ->and(DB::table('feedback_votes')->pluck('user_id')->all())->toBe([$workspace->owner_id]);
});

it('forgets which announcements a deleted account saw', function () {
    [$user, $other] = User::factory()->count(2)->create();
    $announcement = Announcement::query()->create(['text_ar' => 'جديد', 'text_en' => 'New', 'published_at' => now()]);
    foreach ([$user, $other] as $person) {
        app(NoteAnnouncement::class)->handle($person, $announcement->id, closed: true);
    }

    deleteAccountOf($user);
    $this->travel(31)->days();
    $this->artisan('account:purge')->assertSuccessful();
    expect(DB::table('announcement_people')->pluck('user_id')->all())->toBe([$other->id]);
});

it('leaves nothing of what an admin typed about a person or a workspace that is gone', function () {
    $user = User::factory()->create();
    $workspace = Tenants::workspace($user);
    $other = Tenants::workspace();
    $admin = User::factory()->create()->forceFill(['super_admin_at' => now()]);
    $admin->save();
    foreach ([$workspace, $other] as $one) {
        $device = $one->owner->devices()->create(['platform' => 'web', 'name' => 'Phone of Unmistakable', 'last_seen_at' => now()]);
        app(RevokeUserDevice::class)->handle($admin, $one->owner, $device);
        app(GiveAllowance::class)->handle($admin, $one, 'ai_credits', 5, null, 'Unmistakable asked');
        app(CloseWorkspace::class)->handle($admin, $one, 'Unmistakable owes us');
        app(RestoreWorkspace::class)->handle($admin, $one->refresh());
        app(SuspendUser::class)->handle($admin, $one->owner, 'Unmistakable was rude');
        app(RestoreUser::class)->handle($admin, $one->owner);
        $acting = Impersonation::query()->create(['admin_id' => $admin->id, 'user_id' => $one->owner_id, 'reason' => 'Unmistakable lost a payment', 'started_at' => now(), 'expires_at' => now(), 'ended_at' => now()]);
        app(AdminAudit::class)->record($admin, 'impersonation.started', $one->owner, ['impersonation' => $acting->id, 'reason' => 'Unmistakable lost a payment']);
    }
    $ofOther = mentions('Unmistakable');
    expect($ofOther['admin_audit_log'])->toBe(10);

    asSomebodyNew();
    deleteAccountOf($user);
    $this->travel(31)->days();
    $this->artisan('account:purge')->assertSuccessful();

    // Of the others everything is still there.
    expect(mentions('Unmistakable'))->toBe(array_map(fn (int $count): int => intdiv($count, 2), $ofOther));
    $entries = fn (string $action) => DB::table('admin_audit_log')->where('action', $action)->whereIn('subject_id', [$user->id, $workspace->id])->sole();
    expect(json_decode($entries('workspace.allowance_given')->changes, true))->toEqual(['metric' => 'ai_credits', 'amount' => 5, 'until' => null])
        ->and(json_decode($entries('user.device_revoked')->changes, true))->toBe(['platform' => 'web'])
        ->and(json_decode($entries('impersonation.started')->changes, true))->toHaveCount(1)
        ->and(DB::table('admin_audit_log')->where('admin_id', $admin->id)->count())->toBe(14);
});

it('keeps what others owe for an expense and a loan from a private account that is gone', function () {
    $workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    Features::enable($workspace, 'people_ledger', 'shared_expenses');
    $user = Tenants::member($workspace, user: User::factory()->create(['name' => 'Karim Unmistakable', 'locale' => 'en']));
    [$safe, $cash] = [privateAccount($workspace, $user, 'Unmistakable safe'), Accounts::make($workspace, [], 100000)];
    [$sara, $mona] = [contactOf($workspace, 'Sara'), contactOf($workspace, 'Mona')];
    $split = splitOf($workspace, $safe, [$sara, $mona], 9000, ['title' => 'Dinner', 'group_label' => 'Unmistakable trip'], as: $user);
    $loan = loanOf($workspace, $sara, $safe, 700, data: ['description' => 'Unmistakable loan'], as: $user);
    // One that everybody sees stays as it is.
    $shared = splitOf($workspace, $cash, $sara, 100, as: $user);
    $dues = Tenants::within($workspace, fn () => $split->shares()->whereNotNull('due_id')->pluck('due_id')->all());
    // A part of it is paid already, once to the account that goes.
    foreach ([$cash->id => $workspace->owner, $safe->id => $user] as $account => $by) {
        Tenants::as($this, $by, $workspace)->postJson("/api/v1/dues/{$dues[0]}/settle", ['account_id' => $account, 'amount' => ['amount' => 1000, 'currency' => 'EGP']])->assertCreated();
    }
    asSomebodyNew();
    deleteAccountOf($user);
    $this->travel(31)->days();
    $this->artisan('account:purge')->assertSuccessful();

    expect(mentions('Unmistakable'))->toBe([])->and(mentions($split->id))->not->toHaveKeys(['shared_expenses', 'shared_expense_shares', 'dues']);
    $owner = fn () => Tenants::as($this, $workspace->owner, $workspace);
    $owner()->getJson("/api/v1/dues/{$dues[0]}")->assertOk()->assertContract()->assertJsonPath('data.origin', null)->assertJsonPath('data.settled.amount', 2000)->assertJsonPath('data.can.update', true);
    $owner()->deleteJson("/api/v1/dues/{$dues[1]}")->assertNoContent();
    $owner()->getJson("/api/v1/loans/{$loan->id}")->assertOk()->assertContract()->assertJsonPath('data.transaction', null)->assertJsonPath('data.due.remaining.amount', 700);
    $owner()->getJson('/api/v1/shared-expenses')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $shared->id);
    Transactions::assertBalanced($workspace);
    assertDuesAddUp($workspace);
    $this->artisan('transactions:check-balances')->assertSuccessful();
});

it('keeps the goals and budgets of a deleted account, and forgets what only it had spent', function () {
    $workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    Features::enable($workspace, 'budgets', 'goals');
    $user = Tenants::member($workspace, user: User::factory()->create(['name' => 'Karim Unmistakable', 'locale' => 'en']));
    planBy($workspace, 'category_limit');
    $category = someCategory($workspace);
    Tenants::as($this, $workspace->owner, $workspace)->postJson('/api/v1/budgets', ['scope_type' => 'category', 'scope_id' => $category->id, 'amount' => money(1000)])->assertCreated();
    [$jar, $later] = [privateAccount($workspace, $user), Accounts::make($workspace, as: $user)];
    Transactions::expense($workspace, $jar, 2000, ['lines' => [['category_id' => $category->id]]], as: $user);
    expect(Tenants::within($workspace, fn () => BudgetAlert::query()->pluck('for_user_id')->unique()->all()))->toBe([$user->id]);

    [$goal, $gone] = [goalOf($workspace, 100, ['account_id' => $later->id], $user), goalOf($workspace, 100, by: $user)];
    [$income, $other] = [Transactions::income($workspace, $later, 100, ['description' => 'Karim bonus'], as: $user), Transactions::income($workspace, $later, 50, as: $user)];
    putAside($workspace, $goal, 100, $income, by: $user);
    putAside($workspace, $gone, 50, $other, by: $user);
    Tenants::as($this, $workspace->owner, $workspace)->deleteJson("/api/v1/goals/{$gone->id}")->assertNoContent();
    // Hidden after it was chosen.
    Tenants::as($this, $user, $workspace)->patchJson("/api/v1/accounts/{$later->id}", ['visibility' => 'private'])->assertOk();
    asSomebodyNew();
    deleteAccountOf($user);
    $this->travel(31)->days();
    $this->artisan('account:purge')->assertSuccessful();

    expect(mentions('Unmistakable'))->toBe([])->and(Tenants::within($workspace, fn () => Transaction::query()->whereKey([$income->id, $other->id])->pluck('description', 'id')->all()))->toBe([$income->id => null])
        ->and(Tenants::within($workspace, fn () => BudgetAlert::query()->count()))->toBe(0);
    $owner = Tenants::as($this, $workspace->owner, $workspace);
    $owner->getJson("/api/v1/goals/{$goal->id}")->assertOk()->assertContract()->assertJsonPath('data.status', 'reached')->assertJsonPath('data.saved', money(100))->assertJsonPath('data.account', null);
    $owner->getJson("/api/v1/goals/{$goal->id}/contributions")->assertOk()->assertJsonPath('data.0.created_by.name', 'Deleted account')->assertJsonPath('data.0.transaction_id', null)->assertJsonPath('data.0.counts', true);
    expect(Tenants::within($workspace, fn () => DB::table('savings_goals')->whereNotNull('account_id')->count()))->toBe(0);
    Transactions::assertBalanced($workspace);
});

it('removes a closed company with its branches and departments', function () {
    $workspace = Tenants::workspace(attributes: ['type' => 'business', 'base_currency' => 'EGP']);
    Features::enable($workspace, 'branches', 'departments');
    [$branch, $part, $account] = [companyBranch($workspace), companyDepartment($workspace, 'Marketing', companyDepartment($workspace)), Accounts::make($workspace)];
    Tenants::as($this, $workspace->owner, $workspace)->putJson("/api/v1/branches/{$branch->id}/accounts", ['account_ids' => [$account->id]])->assertOk();
    Transactions::expense($workspace, $account, 5, ['branch_id' => $branch->id, 'lines' => [['department_id' => $part->id]]]);
    Tenants::as($this, $workspace->owner, $workspace)->deleteJson("/api/v1/workspaces/{$workspace->id}")->assertNoContent();
    $this->travel(31)->days();
    $this->artisan('account:purge')->assertSuccessful();
    expect(mentions($workspace->id))->toBe([]);
});

it('leaves no branch or department on what stays of a private account', function () {
    $workspace = Tenants::workspace(attributes: ['type' => 'business', 'base_currency' => 'EGP']);
    Features::enable($workspace, 'branches', 'departments');
    $user = Tenants::member($workspace, user: User::factory()->create(['name' => 'Karim Unmistakable']));
    [$branch, $department, $jar] = [companyBranch($workspace, by: $user), companyDepartment($workspace, by: $user), privateAccount($workspace, $user)];
    Tenants::as($this, $user, $workspace)->putJson("/api/v1/branches/{$branch->id}/accounts", ['account_ids' => [$jar->id]])->assertOk();
    Transactions::expense($workspace, $jar, 5, ['branch_id' => $branch->id, 'lines' => [['department_id' => $department->id]]], as: $user);
    // It stays without its details, because the shared account got it.
    Transactions::transfer($workspace, $jar, Accounts::make($workspace), 100, ['branch_id' => $branch->id], as: $user);
    asSomebodyNew();
    deleteAccountOf($user);
    $this->travel(31)->days();
    $this->artisan('account:purge')->assertSuccessful();

    $left = Tenants::within($workspace, fn () => [
        DB::table('accounts')->where('id', $jar->id)->whereNotNull('branch_id')->count(), DB::table('transactions')->where('account_id', $jar->id)->pluck('branch_id')->all(),
        DB::table('transaction_lines')->whereNotNull('department_id')->count(), DB::table('branches')->pluck('name')->all(), DB::table('departments')->pluck('name')->all(),
    ]);
    expect(mentions('Unmistakable'))->toBe([])->and($left)->toBe([0, [null], 0, ['Downtown'], ['Sales']]);
    Transactions::assertBalanced($workspace);
});

it('keeps what a deleted account wrote down about a shared car, without the money from a private account', function () {
    $workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    Features::enable($workspace, 'cost_centers', 'scheduled');
    $user = Tenants::member($workspace, user: User::factory()->create(['name' => 'Karim Unmistakable']));
    [$car, $jar, $later] = [carOf($workspace), privateAccount($workspace, $user), Accounts::make($workspace, as: $user)];
    $gone = fuelLogOf($workspace, $car, ['amount' => Money::of(500, 'EGP'), 'account_id' => $jar->id, 'odometer' => 700], $user);
    $kept = fuelLogOf($workspace, $car, ['amount' => Money::of(600, 'EGP'), 'account_id' => Accounts::make($workspace)->id], $user);
    $item = repeatingItem($workspace, $later, ['schedule' => ['frequency' => 'monthly', 'starts_on' => now()->addMonth()->toDateString()]], $user);
    $reminder = reminderOf($workspace, $car, ['scheduled_item_id' => $item->id], $user);
    // Hidden after it was chosen.
    Tenants::as($this, $user, $workspace)->patchJson("/api/v1/accounts/{$later->id}", ['visibility' => 'private'])->assertOk();
    asSomebodyNew();
    deleteAccountOf($user);
    $this->travel(31)->days();
    $this->artisan('account:purge')->assertSuccessful();

    expect(mentions('Unmistakable'))->toBe([])->and(Tenants::within($workspace, fn () => Transaction::query()->pluck('id')->all()))->toBe([$kept->transaction_id])
        ->and(Tenants::within($workspace, fn () => DB::table('asset_reminders')->where('id', $reminder->id)->value('scheduled_item_id')))->toBeNull();
    $logs = Tenants::as($this, $workspace->owner, $workspace)->getJson("/api/v1/cost-centers/{$car->id}/logs")->assertOk()->assertContract()->json('data');
    expect(array_map(fn (array $log) => [$log['id'], $log['odometer'], $log['expense']['amount']['amount'] ?? null], $logs))->toBe([[$kept->id, null, 600], [$gone->id, 700, null]]);
});

it('waits for a workspace that is not gone yet', function () {
    $user = User::factory()->create();
    $workspace = Tenants::workspace($user);
    deleteAccountOf($user);
    // Support opened the workspace again and not the account.
    Workspace::withTrashed()->find($workspace->id)->forceFill(['purge_after' => null])->restore();

    $this->travel(31)->days();
    $this->artisan('account:purge')->assertFailed();
    expect(User::withTrashed()->find($user->id)->purged_at)->toBeNull()->and($workspace->refresh()->trashed())->toBeFalse();
});

it('removes the private holdings and the zakat of a deleted account, and nothing of the others', function () {
    $workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    Features::enable($workspace, 'holdings', 'scheduled', 'zakat');
    $user = Tenants::member($workspace, 'admin', User::factory()->create(['name' => 'Karim Unmistakable', 'locale' => 'en']));
    [$safe, $later] = [privateAccount($workspace, $user, 'Unmistakable safe'), Accounts::make($workspace, as: $user)];
    $pays = ['type' => 'certificate', 'return_rate' => '12', 'payout_frequency' => 'monthly', 'matures_on' => '2040-01-01'];
    $hidden = holdingOf($workspace, [...$pays, 'name' => 'Unmistakable certificate', 'visibility' => 'private', 'payout_account_id' => $safe->id], $user);
    valueHolding($workspace, $hidden, 5, '2026-01-01', $user);
    $shared = holdingOf($workspace, [...$pays, 'name' => 'Certificate of everybody', 'payout_account_id' => $later->id], $user);
    zakatPaid($workspace, $user, $safe, 500);
    $owners = zakatPaid($workspace, $workspace->owner, $later, 700);
    // Hidden after it was chosen, and after somebody else paid from it.
    Tenants::as($this, $user, $workspace)->patchJson("/api/v1/accounts/{$later->id}", ['visibility' => 'private'])->assertOk();
    asSomebodyNew();
    deleteAccountOf($user);
    $this->travel(31)->days();
    $this->artisan('account:purge')->assertSuccessful();

    expect(mentions('Unmistakable'))->toBe([])->and(mentions($hidden->id))->toBe([])
        ->and(DB::table('zakat_calculations')->pluck('owner_user_id')->all())->toBe([$workspace->owner_id]);
    $owner = Tenants::as($this, $workspace->owner, $workspace);
    $owner->getJson("/api/v1/holdings/{$shared->id}")->assertOk()->assertContract()->assertJsonPath('data.payout.status', 'incomplete')->assertJsonPath('data.payout.account', null)->assertJsonPath('data.payout.scheduled_item_id', null)->assertJsonPath('data.worth.amount', money(30000000));
    $owner->getJson('/api/v1/zakat/calculations')->assertOk()->assertContract()->assertJsonPath('data.0.id', $owners->id)->assertJsonPath('data.0.paid', money(700))->assertJsonPath('data.0.payments.0.account', null);
    Transactions::assertBalanced($workspace);
});

it('has decided for every table what happens to a person in it', function () {
    // A new table with a person in it fails here: decide in Actions\PurgeUser what becomes of its rows, then add it.
    $columns = collect(DB::select(<<<'SQL'
        select c.conrelid::regclass::text || '.' || a.attname as name from pg_constraint c
        join pg_attribute a on a.attrelid = c.conrelid and a.attnum = c.conkey[1]
        where c.contype = 'f' and c.confrelid = 'users'::regclass
        SQL))->pluck('name')->sort()->values()->all();

    expect($columns)->toBe([
        // The row says who recorded or decided something. It stays, by "Deleted account".
        'accounts.created_by', 'accounts.holder_user_id',
        // Private accounts and what is in them: Actions\ErasePrivateAccounts.
        'accounts.owner_user_id',
        'activity_log.impersonated_by', 'activity_log.user_id', 'admin_audit_log.admin_id',
        // The record of support access: who and when. The reason that was typed goes.
        'admin_impersonations.admin_id', 'admin_impersonations.user_id',
        // What support noted about a person goes with them. Who noted it about somebody else stays, by "Deleted account".
        'admin_user_notes.updated_by', 'admin_user_notes.user_id',
        // The chats of a person, and what Claude wrote about their months, hang on `ai_consents`, not on `users`. What Claude cost stays, by nobody and nowhere.
        'ai_consents.user_id', 'ai_jobs.user_id',
        // Who last changed the limits of Claude. It stays, by "Deleted account".
        'ai_settings.updated_by',
        // What we showed a person goes with them. Who wrote it stays, by "Deleted account".
        'announcement_people.user_id', 'announcements.created_by', 'announcements.updated_by',
        'asset_logs.created_by', 'asset_reminders.created_by',
        'attachments.uploaded_by',
        'branches.created_by',
        // What only their own spending reached: gone.
        'budget_alerts.for_user_id',
        'budgets.created_by', 'calendar_feeds.user_id', 'categories.created_by', 'contacts.created_by', 'contacts.linked_user_id', 'cost_centers.created_by',
        'data_exports.user_id', 'departments.created_by', 'due_payments.created_by', 'dues.created_by',
        // Files of reports, gone with their files.
        'exports.user_id',
        // Messages to us go, a public idea stays without them. Votes go.
        'feedback_items.user_id', 'feedback_votes.user_id',
        'forecast_scenarios.user_id', 'goal_contributions.created_by',
        'holdings.created_by',
        // Gone, with its estimates and its plan.
        'holdings.owner_user_id',
        'invoices.created_by',
        // Which super-admin stopped a feature. It stays.
        'module_pauses.paused_by',
        'notification_preferences.user_id', 'notifications.user_id', 'onboarding_responses.user_id',
        'product_events.user_id', 'projects.created_by', 'push_devices.user_id',
        'reconciliations.created_by', 'savings_goals.created_by', 'scheduled_items.created_by',
        // Private exactly when its account is, and goes with it.
        'scheduled_items.owner_user_id', 'scheduled_occurrences.owner_user_id', 'shared_expenses.created_by', 'tags.created_by', 'time_entries.user_id',
        'transaction_templates.created_by', 'transaction_templates.user_id',
        'transactions.approved_by', 'transactions.created_by', 'transactions.owner_user_id',
        'user_devices.user_id', 'user_ui_prefs.user_id',
        // Which super-admin gave a workspace more. It stays.
        'workspace_allowances.given_by',
        'workspace_members.invited_by', 'workspace_members.user_id', 'workspace_modules.enabled_by', 'workspaces.owner_id',
        // Nobody else ever saw it: gone.
        'zakat_calculations.owner_user_id', 'zakat_profiles.owner_user_id',
    ]);
});

it('takes every tenant table along with its workspace', function () {
    // A table that has a workspace and no cascade would keep a closed workspace from being removed, or outlive it.
    $loose = collect(DB::select(<<<'SQL'
        select c.table_name from information_schema.columns c
        where c.table_schema = 'public' and c.column_name = 'workspace_id'
            and not exists (select 1 from pg_constraint k where k.contype = 'f' and k.conrelid = c.table_name::regclass and k.confrelid = 'workspaces'::regclass and k.confdeltype = 'c')
        SQL))->pluck('table_name')->all();

    // Not a tenant's: they only say where somebody was when they asked Claude or wrote to us, and forget that with the workspace.
    expect($loose)->toEqualCanonicalizing(['ai_jobs', 'feedback_items']);
});
