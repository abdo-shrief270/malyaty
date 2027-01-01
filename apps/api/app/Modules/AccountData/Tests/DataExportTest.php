<?php

use App\Modules\AccountData\Jobs\BuildDataExportJob;
use App\Modules\AccountData\Models\DataExport;
use App\Modules\AccountData\Notifications\DataExportReady;
use App\Modules\AccountData\Support\Csv;
use App\Modules\AccountData\Support\WorkspaceExport;
use App\Modules\Accounts\Actions\UpdateAccount;
use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Admin\Actions\ChangeUserNote;
use App\Modules\Admin\Actions\GiveAllowance;
use App\Modules\Ai\Testing\FakeClaude;
use App\Modules\Auth\Models\User;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Feedback\Models\FeedbackItem;
use App\Modules\Feedback\Models\FeedbackVote;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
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

/**
 * Asks for a copy as the user, downloads it as the settings page does, and opens it.
 *
 * @return array<string, string> content by name
 */
function copyOf(User $user): array
{
    asSomebodyNew();
    signedInBrowser($user);
    fresh()->postJson('/api/v1/me/data-export')->assertStatus(202)->assertContract();
    fresh()->getJson('/api/v1/me/data-export')->assertOk()->assertContract()->assertJsonPath('data.status', 'ready');
    $url = fresh()->postJson('/api/v1/me/data-export/link')->assertOk()->assertContract()->json('data.url');
    $response = asSomebodyNew()->get($url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');

    $path = (string) tempnam(sys_get_temp_dir(), 'zip');
    file_put_contents($path, $response->streamedContent());
    $zip = new ZipArchive;
    expect($zip->open($path))->toBeTrue();
    $files = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $files[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
    }
    $zip->close();
    unlink($path);

    return $files;
}

/** @return list<array<string, string>> the rows by column name */
function rowsOf(string $csv): array
{
    $handle = fopen('php://memory', 'r+');
    fwrite($handle, (string) preg_replace('/^\x{FEFF}/u', '', $csv));
    rewind($handle);
    $headers = fgetcsv($handle, escape: '');
    $rows = [];
    while (($row = fgetcsv($handle, escape: '')) !== false) {
        $rows[] = array_combine($headers, $row);
    }

    return $rows;
}

it('writes cells that run nothing, wherever a spreadsheet splits the lines', function () {
    app()->setLocale('en');
    $path = (string) tempnam(sys_get_temp_dir(), 'csv-');
    $csv = new Csv($path, ['Name', 'Amount', 'Yours']);
    $csv->add(["x;=cmd|'/Ccalc'!A0", '-10.50', true]);
    $csv->add([' =1', "-5\n", 7]);
    $csv->add(['a;b', null, "Milk\n+1"]);
    $csv->close();
    expect((string) file_get_contents($path))->toBe("\u{FEFF}Name,Amount,Yours\n\"x;'=cmd|'/Ccalc'!A0\",-10.50,yes\n\"' =1\",\"'-5\n\",7\n\"a;b\",,\"Milk\n'+1\"\n");
    unlink($path);
});

it('gives the owner everything they see in their workspace, and nobody\'s private things', function () {
    $user = User::factory()->create(['name' => 'Nour', 'email' => 'nour@example.test', 'locale' => 'en']);
    $workspace = Tenants::workspace($user, ['name' => 'بيت/نور']);
    $member = Tenants::member($workspace);
    $category = someCategory($workspace);
    $cash = Accounts::make($workspace, ['name' => 'Cash box'], 100000);
    $coffee = Transactions::expense($workspace, $cash, 4550, ['description' => '=HYPERLINK("http://evil.test")', 'lines' => [['category_id' => $category->id, 'note' => 'With milk']]], as: $member);
    receiptOn($this, $workspace, $member, $coffee, 'قهوة.pdf');
    $hidden = privateAccount($workspace, $member, 'Hidden from the owner');
    $secret = Transactions::expense($workspace, $hidden, 999, ['description' => 'Hidden expense'], as: $member);
    receiptOn($this, $workspace, $member, $secret, 'hidden.pdf');
    halfPaidDue($workspace, $hidden, $member);
    countedLess($workspace, privateAccount($workspace, $user, 'My own'), $user, 'Counted by me');
    countedLess($workspace, $hidden, $member, 'Hidden count');

    $files = copyOf($user);
    $folder = '01-بيت نور';

    expect(rowsOf($files['profile.csv'])[0])->toMatchArray(['Name' => 'Nour', 'Email' => 'nour@example.test'])
        ->and(rowsOf($files['workspaces.csv'])[0])->toMatchArray(['Folder' => $folder, 'Name' => 'بيت/نور', 'Yours' => 'yes'])
        ->and($files['README.txt'])->toContain('copy of your')
        ->and(array_column(rowsOf($files["{$folder}/accounts.csv"]), 'Name'))->toBe(['Cash box', 'My own'])
        ->and(rowsOf($files["{$folder}/accounts.csv"])[0])->toMatchArray(['Balance now' => '954.50', 'Private' => 'no'])
        ->and(rowsOf($files["{$folder}/reconciliations.csv"]))->toHaveCount(1)
        ->and(rowsOf($files["{$folder}/reconciliations.csv"])[0])->toMatchArray(['Account' => 'My own', 'Difference' => '-2.50', 'Note' => 'Counted by me'])
        ->and(rowsOf($files["{$folder}/transactions.csv"]))->toHaveCount(2)
        ->and(rowsOf($files["{$folder}/transactions.csv"])[0])->toMatchArray([
            'ID' => $coffee->id, 'Amount' => '45.50', 'Currency' => 'EGP', 'Category' => $category->name, 'Note' => 'With milk',
            // It must not run when the file is opened.
            'Description' => '\'=HYPERLINK("http://evil.test")', 'Recorded by' => $member->name,
        ])
        // The payment shows its amount, as the screen does, and not where it came from.
        ->and(rowsOf($files["{$folder}/due_payments.csv"])[0])->toMatchArray(['Amount' => '200.00', 'Transaction ID' => ''])
        ->and(rowsOf($files["{$folder}/dues.csv"])[0])->toMatchArray(['Contact' => 'Mona', 'Amount' => '500.00', 'Settled' => '200.00'])
        ->and(rowsOf($files["{$folder}/files.csv"]))->toHaveCount(1)
        ->and($files[$folder.'/'.rowsOf($files["{$folder}/files.csv"])[0]['File']])->toStartWith('%PDF-1.4');
    foreach ($files as $name => $content) {
        expect($name.$content)->not->toContain('Hidden')->not->toContain('hidden.pdf')->not->toContain($hidden->id)->not->toContain($secret->id);
    }

    Notification::assertSentTo($user, DataExportReady::class, fn (DataExportReady $mail): bool => str_ends_with($mail->url, '/en/app/settings/data') && $mail->toMail($user)->subject !== '');
    expect(glob(sys_get_temp_dir().'/export-*'))->toBe([]);
});

it('says nothing of what support noted or gave', function () {
    $workspace = Tenants::workspace(User::factory()->create(['locale' => 'en']));
    $admin = User::factory()->create(['name' => 'Unseen admin']);
    app(GiveAllowance::class)->handle($admin, $workspace, 'ai_credits', 5, null, 'Unseen reason');
    app(ChangeUserNote::class)->handle($admin, $workspace->owner, 'Unseen note');
    expect(implode('', copyOf($workspace->owner)))->not->toContain('Unseen');
});

it('has what repeats, without what others keep private', function () {
    $this->travelTo('2026-03-15 10:00:00');
    $workspace = Tenants::workspace(User::factory()->create(['locale' => 'en']), ['name' => 'Home']);
    $member = Tenants::member($workspace);
    repeatingItem($workspace, Accounts::make($workspace, ['name' => 'Cash box']));
    repeatingItem($workspace, privateAccount($workspace, $member, 'Hidden'), ['title' => 'Secret'], by: $member);

    $file = collect(copyOf($workspace->owner))->sole(fn (string $content, string $name) => str_ends_with($name, 'scheduled_items.csv'));
    expect(rowsOf($file))->toHaveCount(1)
        ->and(rowsOf($file)[0])->toMatchArray(['Title' => 'Rent', 'Account' => 'Cash box', 'Amount' => '5000.00', 'Repeats' => 'monthly', 'Next on' => '2026-04-01']);
});

it('has what was split, without what others keep private', function () {
    $workspace = Tenants::workspace(User::factory()->create(['locale' => 'en']), ['name' => 'Home', 'base_currency' => 'EGP']);
    Features::enable($workspace, 'people_ledger', 'shared_expenses');
    $member = Tenants::member($workspace, user: User::factory()->create(['locale' => 'en']));
    $sara = contactOf($workspace, 'Sara');
    splitOf($workspace, Accounts::make($workspace), $sara, 9001, ['group_label' => 'Trip']);
    splitOf($workspace, privateAccount($workspace, $member, 'Hidden'), $sara, 500, ['group_label' => 'Secret'], as: $member);
    $tables = fn (User $user) => collect(copyOf($user))->mapWithKeys(fn (string $content, string $name) => [basename($name, '.csv') => $content])->only(['shared_expenses', 'shares'])->map(rowsOf(...))->all();

    $all = $tables($workspace->owner);
    expect($all['shared_expenses'])->toHaveCount(1)->and($all['shared_expenses'][0])->toMatchArray(['Title' => 'Dinner', 'Group' => 'Trip', 'Total' => '90.01', 'Your part' => '45.01'])
        ->and($all['shares'])->toHaveCount(1)->and($all['shares'][0])->toMatchArray(['Shared expense ID' => $all['shared_expenses'][0]['ID'], 'Contact' => 'Sara', 'Amount' => '45.00', 'Settled' => '0.00']);
    expect(array_column($tables($member)['shared_expenses'], 'Group'))->toBe(['Secret']);
});

it('gives a member what they recorded themselves in the workspace of somebody else', function () {
    $workspace = Tenants::workspace();
    $user = Tenants::member($workspace, user: User::factory()->create(['locale' => 'ar']));
    $viewer = Tenants::member($workspace, Role::VIEWER);
    $shared = Accounts::make($workspace, ['name' => 'Company bank']);
    Transactions::income($workspace, $shared, 100, ['description' => 'By the owner']);
    Transactions::expense($workspace, $shared, 100, ['description' => 'By me'], as: $user);
    $mine = privateAccount($workspace, $user, 'My own');
    Transactions::expense($workspace, $mine, 100, ['description' => 'Mine and private'], as: $user);
    Tenants::workspace(null, ['name' => 'Not theirs at all']);
    $claude = FakeClaude::install($user, $workspace->owner);
    foreach ([$user, $workspace->owner] as $member) {
        $claude->says('Hello')->says('Nice');
        Tenants::as($this, $member, $workspace)->postJson('/api/v1/assistant/conversations', ['text' => "I am {$member->id}"])->assertCreated();
        Tenants::as($this, $member, $workspace)->post('/api/v1/assistant/conversations', ['photo' => UploadedFile::fake()->image('a.jpg')], ['Accept' => 'application/json'])->assertCreated();
        $claude->gives(['headline' => "The month of {$member->name}", 'points' => [['tone' => 'plain', 'title' => 'Spending', 'text' => 'This went out.', 'amount' => $member->is($user) ? '2.00 EGP' : null]]]);
        Tenants::as($this, $member, $workspace)->postJson('/api/v1/assistant/insights', ['month' => now('Africa/Cairo')->format('Y-m')])->assertOk()->assertJsonPath('data.status', 'done');
    }

    $files = copyOf($user);
    $folder = collect(array_keys($files))->first(fn (string $name) => str_ends_with($name, '/transactions.csv'));
    $folder = dirname($folder);
    expect(array_column(rowsOf($files["{$folder}/transactions.csv"]), 'الوصف'))->toBe(['By me', 'Mine and private'])
        ->and(array_column(rowsOf($files["{$folder}/accounts.csv"]), 'الاسم'))->toBe(['My own'])
        ->and(array_column(rowsOf($files["{$folder}/chats.csv"]), 'النص'))->toBe(["I am {$user->id}", 'Hello', 'صورة', 'Nice'])
        ->and(array_map(array_values(...), array_map(fn (array $row) => array_slice($row, 2), rowsOf($files["{$folder}/insights.csv"]))))->toBe([['', "The month of {$user->name}", '', ''], ['Spending', 'This went out.', 'EGP', '2.00']])
        ->and(rowsOf($files['workspaces.csv']))->toHaveCount(1);

    expect(rowsOf(copyOf($viewer)["{$folder}/transactions.csv"] ?? ''))->toBe([]);
});

it('takes along what the member chose to be told about, and nobody else\'s', function () {
    $workspace = Tenants::workspace(User::factory()->create(['locale' => 'en']));
    $member = Tenants::member($workspace, Role::ADMIN, User::factory()->create(['locale' => 'en']));
    Tenants::as($this, $member, $workspace)->putJson('/api/v1/notification-preferences', ['groups' => [['key' => 'dues', 'push' => false, 'email' => true]], 'days_before' => 7])->assertOk();
    $of = fn (User $user) => collect(copyOf($user))->first(fn (string $content, string $name) => str_ends_with($name, '/notification_preferences.csv'));
    expect(array_map(array_values(...), rowsOf($of($member))))->toBe([['dues', 'no', 'yes', ''], ['reminders.days_before', '', '', '7']])
        ->and($of($workspace->owner))->toBeNull();
});

/** The tables of one workspace: its folder alone, without the archive around it. */
function tablesOf(Workspace $workspace, User $user, bool $isOwner): array
{
    $folder = sys_get_temp_dir().'/export-test-'.bin2hex(random_bytes(6));
    mkdir($folder);
    Tenants::within($workspace, fn () => app(WorkspaceExport::class)->write($user, $isOwner, $folder), as: $user);
    $tables = collect(glob("{$folder}/*.csv"))->mapWithKeys(fn (string $file): array => [basename($file, '.csv') => rowsOf((string) file_get_contents($file))])->all();
    File::deleteDirectory($folder);

    return $tables;
}

it('takes along projects, invoices and time', function () {
    $workspace = Tenants::workspace(User::factory()->create(['locale' => 'en']), ['base_currency' => 'EGP']);
    Features::enable($workspace, 'projects', 'invoicing', 'time_tracking');
    $member = Tenants::member($workspace);
    $project = projectOf($workspace, contactOf($workspace, 'Nile Coffee', ['email' => 'pay@nile.example']), ['budget' => Money::of(500000, 'EGP')]);
    milestoneOf($workspace, $project, 12345);
    timeOf($workspace, $project, 90, ['note' => 'Menu page'], $member);
    invoiceOf($workspace, ['project_id' => $project->id, 'items' => [['description' => 'Design', 'quantity' => '2.5', 'unit_amount' => Money::of(1000, 'EGP')]], 'discount' => Money::of(50, 'EGP')], isIssued: true);

    app()->setLocale('en');
    $all = tablesOf($workspace, $workspace->owner, true);
    expect($all['projects'][0])->toMatchArray(['Name' => 'Website', 'Contact' => 'Nile Coffee', 'Budget' => '5000.00', 'Hourly rate' => ''])
        ->and($all['milestones'][0])->toMatchArray(['Project' => 'Website', 'Title' => 'Design', 'Amount' => '123.45', 'Status' => 'planned'])
        ->and($all['invoices'][0])->toMatchArray(['Number' => 'INV-0001', 'Status' => 'sent', 'Contact' => 'Nile Coffee', 'Email' => 'pay@nile.example', 'Subtotal' => '25.00', 'Discount' => '0.50', 'Total' => '24.50', 'Paid' => '0.00'])
        ->and($all['invoice_items'][0])->toMatchArray(['Description' => 'Design', 'Quantity' => '2.50', 'Price' => '10.00', 'Total' => '25.00'])
        ->and($all['time'][0])->toMatchArray(['Project' => 'Website', 'Worked by' => $member->name, 'Minutes' => '90', 'Billable' => 'yes', 'Note' => 'Menu page'])
        ->and($all['invoice_settings'])->toHaveCount(1);
    $own = tablesOf($workspace, $member, false);
    expect($own['time'])->toHaveCount(1)->and([$own['projects'], $own['milestones'], $own['invoices'], $own['invoice_items']])->toBe([[], [], [], []])->and($own)->not->toHaveKey('invoice_settings');
});

it('takes along what they wrote to us and the ideas they voted for', function () {
    [$user, $other] = User::factory()->count(2)->create(['locale' => 'en']);
    $write = fn (User $by, array $attributes) => FeedbackItem::query()->create(['user_id' => $by->id, 'kind' => 'idea', 'platform' => 'web', 'locale' => 'en', ...$attributes]);
    $mine = $write($user, ['title' => 'Mine', 'body' => 'More of it', 'answer' => 'Thank you', 'answered_at' => now(), 'admin_note' => 'Hidden note']);
    $public = $write($other, ['title' => 'Of everybody', 'is_public' => true]);
    $notAnyMore = $write($other, ['title' => 'Hidden again']);
    foreach ([$mine, $public, $notAnyMore] as $item) {
        FeedbackVote::query()->create(['item_id' => $item->id, 'user_id' => $user->id]);
    }

    $files = copyOf($user);
    expect(rowsOf($files['feedback.csv']))->toHaveCount(1)
        ->and(rowsOf($files['feedback.csv'])[0])->toMatchArray(['ID' => $mine->id, 'Kind' => 'idea', 'Title' => 'Mine', 'Text' => 'More of it', 'Status' => 'new', 'Answer' => 'Thank you'])
        ->and(array_column(rowsOf($files['feedback_votes.csv']), 'Title', 'ID'))->toBe([$mine->id => 'Mine', $public->id => 'Of everybody', $notAnyMore->id => ''])
        ->and(implode($files))->not->toContain('Hidden');
});

it('takes along holdings, and the zakat of nobody else', function () {
    $workspace = Tenants::workspace(User::factory()->create(['locale' => 'en']), ['base_currency' => 'EGP']);
    Features::enable($workspace, 'holdings', 'zakat');
    $member = Tenants::member($workspace, 'admin');
    $safe = privateAccount($workspace, $member, 'Hidden');
    valueHolding($workspace, holdingOf($workspace), 90000, '2026-01-01');
    holdingOf($workspace, ['type' => 'gold', 'name' => 'Secret ring', 'visibility' => 'private'], $member);
    $zakat = zakatPaid($workspace, $member, $safe, 500);

    app()->setLocale('en');
    $all = tablesOf($workspace, $workspace->owner, true);
    expect($all['holdings'])->toHaveCount(1)->and($all['holdings'][0])->toMatchArray(['Name' => 'Car', 'Type' => 'vehicle', 'Private' => 'no'])
        ->and(array_column($all['holding_valuations'], 'Amount'))->toContain('900.00')->and($all['metal_prices'][0])->toMatchArray(['Metal' => 'gold', 'Karat' => '21'])
        ->and(array_keys($all))->not->toContain('zakat', 'zakat_profile', 'zakat_payments')->and(json_encode($all))->not->toContain('Secret ring')->not->toContain($zakat->id);
    $own = tablesOf($workspace, $member, false);
    expect($own['holdings'])->toHaveCount(1)->and($own['holdings'][0])->toMatchArray(['Name' => 'Secret ring', 'Grams' => '40.0000', 'Karat' => '21', 'Private' => 'yes'])
        ->and($own['zakat'])->toHaveCount(1)->and($own['zakat'][0])->toMatchArray(['ID' => $zakat->id, 'Paid' => '5.00', 'Nisab by' => 'gold'])
        ->and($own['zakat_payments'][0])->toMatchArray(['Zakat ID' => $zakat->id, 'Amount' => '5.00', 'Status' => 'posted'])
        ->and($own['zakat_profile'][0])->toMatchArray(['Calendar' => 'gregorian'])->and($own)->not->toHaveKey('metal_prices');
});

it('takes along budgets, envelopes and goals', function () {
    $workspace = Tenants::workspace(User::factory()->create(['locale' => 'en']), ['base_currency' => 'EGP']);
    Features::enable($workspace, 'budgets', 'goals', 'projects');
    $member = Tenants::member($workspace);
    $food = categoryOf($workspace);
    $owner = fn () => Tenants::as($this, $workspace->owner, $workspace);
    planBy($workspace, 'percentage', ['needs' => 50, 'wants' => 30, 'savings' => 20]);
    planBy($workspace, 'envelope');
    $owner()->putJson('/api/v1/envelopes', ['envelopes' => [['category_id' => $food->id, 'amount' => money(700)]]])->assertOk();
    planBy($workspace, 'category_limit');
    $owner()->postJson('/api/v1/budgets', ['scope_type' => 'category', 'scope_id' => $food->id, 'amount' => money(12345)])->assertCreated();
    $owner()->postJson('/api/v1/budgets', ['scope_type' => 'project', 'scope_id' => projectOf($workspace)->id, 'amount' => money(500)])->assertCreated();
    $goal = goalOf($workspace);
    putAside($workspace, $goal, 250, data: ['note' => 'Bonus'], by: $member);
    app()->setLocale('en');
    $all = tablesOf($workspace, $workspace->owner, true);
    $budgets = array_column($all['budgets'], null, 'Name');
    expect($budgets['Food'])->toMatchArray(['Kind' => 'category', 'Amount' => '123.45', 'Percent of the income' => '', 'Carries over' => 'no'])->and($budgets['Website']['Amount'])->toBe('5.00')
        ->and($budgets['needs'])->toMatchArray(['Kind' => 'budget_group', 'Amount' => '', 'Percent of the income' => '50'])
        ->and($all['envelopes'][0])->toMatchArray(['Category' => 'Food', 'Amount' => '7.00'])
        ->and($all['goals'][0])->toMatchArray(['Name' => 'Car', 'Status' => 'active', 'Target' => '100.00', 'Saved' => '2.50'])
        ->and($all['goal_contributions'][0])->toMatchArray(['Goal' => 'Car', 'Amount' => '2.50', 'Note' => 'Bonus', 'Recorded by' => $member->name]);
    $own = tablesOf($workspace, $member, false);
    expect([$own['budgets'], $own['goals'], count($own['goal_contributions'])])->toBe([[], [], 1])->and($own)->not->toHaveKey('envelopes');
});

it('takes along credit cards with their statements and rewards, and the terms of a loan', function () {
    $workspace = Tenants::workspace(User::factory()->create(['locale' => 'en']), ['base_currency' => 'EGP']);
    Features::enable($workspace, 'credit_cards');
    $member = Tenants::member($workspace);
    $card = cardOf($workspace, owes: 12345, account: ['opening_on' => '2020-01-01']);
    rewardOn($workspace, $card);
    cardOf($workspace, account: ['name' => 'Secret', 'visibility' => 'private'], as: $member);
    Tenants::as($this, $workspace->owner, $workspace)->postJson('/api/v1/scheduled-items', borrowed($card, ['schedule' => ['frequency' => 'monthly', 'starts_on' => now()->addDays(2)->toDateString(), 'total_occurrences' => 3]]))->assertCreated();
    app()->setLocale('en');
    $all = tablesOf($workspace, $workspace->owner, true);
    expect($all['credit_cards'])->toHaveCount(1)->and($all['credit_cards'][0])->toMatchArray(['Account' => 'Visa', 'Limit' => '50000.00', 'Statement day' => '5', 'Least to pay (%)' => '5.00'])
        ->and($all['card_statements'])->toHaveCount(1)->and($all['card_statements'][0])->toMatchArray(['Balance on the statement' => '123.45', 'Paid' => '0.00'])
        ->and($all['card_rewards'][0])->toMatchArray(['Points' => '7', 'Amount' => ''])
        ->and($all['scheduled_items'][0])->toMatchArray(['Total' => '1000.00', 'Interest a year (%)' => '12.0000', 'Turn' => '']);
    $own = tablesOf($workspace, $member, false);
    expect(array_column($own['credit_cards'], 'Account'))->toBe(['Secret'])->and($own['card_rewards'])->toBe([]);
});

it('takes along the scenarios of the one who asks, and nobody else\'s', function () {
    $workspace = Tenants::workspace(User::factory()->create(['locale' => 'en']), ['base_currency' => 'EGP']);
    $member = Tenants::member($workspace);
    plansOf($this, $workspace, $member, 'Boat');
    app()->setLocale('en');
    expect(tablesOf($workspace, $workspace->owner, true)['scenarios'])->toBe([])
        ->and(tablesOf($workspace, $member, false)['scenarios'][0])->toMatchArray(['Name' => 'Boat', 'Kind' => 'purchase', 'Title' => 'Boat', 'First day' => '2030-01-01', 'Amount' => '123.45', 'Currency' => 'EGP']);
});

it('leaves out the account and the transaction of a goal that somebody else has hidden', function () {
    $workspace = Tenants::workspace(User::factory()->create(['locale' => 'en']), ['base_currency' => 'EGP']);
    Features::enable($workspace, 'goals');
    $member = Tenants::member($workspace);
    $box = Accounts::make($workspace, ['name' => 'Box'], as: $member);
    $goal = goalOf($workspace, data: ['account_id' => $box->id]);
    putAside($workspace, $goal, 250, $income = Transactions::income($workspace, $box, 250, as: $member));
    app()->setLocale('en');
    $read = function () use ($workspace): array {
        $tables = tablesOf($workspace, $workspace->owner, true);

        return [$tables['goals'][0]['Account'], $tables['goal_contributions'][0]['Transaction ID'], $tables['goal_contributions'][0]['Amount']];
    };
    expect($read())->toBe(['Box', $income->id, '2.50']);
    Tenants::within($workspace, fn () => app(UpdateAccount::class)->handle($box, ['visibility' => 'private']), as: $member);
    expect($read())->toBe(['', '', '2.50']);
});

it('takes along cars with their logs and reminders, and no expense that somebody else has hidden', function () {
    $workspace = Tenants::workspace(User::factory()->create(['locale' => 'en']), ['base_currency' => 'EGP']);
    Features::enable($workspace, 'cost_centers', 'budgets');
    $member = Tenants::member($workspace);
    $car = carOf($workspace, ['plate' => 'ABC 123']);
    $hidden = Accounts::make($workspace, ['visibility' => 'private'], as: $member);
    $log = fuelLogOf($workspace, $car, ['odometer' => 900, 'is_full_tank' => true, 'amount' => Money::of(5, 'EGP'), 'account_id' => $hidden->id], $member);
    reminderOf($workspace, $car, ['due_odometer' => 5000, 'repeat_distance' => 4000, 'amount' => Money::of(1800, 'EGP')]);
    Tenants::as($this, $workspace->owner, $workspace)->postJson('/api/v1/budgets', ['scope_type' => 'cost_center', 'scope_id' => $car->id, 'amount' => money(500)])->assertCreated();
    app()->setLocale('en');
    $all = tablesOf($workspace, $workspace->owner, true);
    expect($all['cost_centers'][0])->toMatchArray(['Type' => 'vehicle', 'Name' => 'Nissan Sunny', 'Plate' => 'ABC 123', 'Model' => '', 'Archived' => 'no'])
        ->and($all['asset_logs'][0])->toMatchArray(['Car or asset' => 'Nissan Sunny', 'Odometer' => '900', 'Litres' => '40.00', 'Full tank' => 'yes', 'Transaction ID' => ''])
        ->and($all['asset_reminders'][0])->toMatchArray(['Car or asset' => 'Nissan Sunny', 'Title' => 'Oil change', 'Due at the odometer' => '5000', 'Repeats every (km)' => '4000', 'Amount' => '18.00'])
        ->and($all['budgets'][0]['Name'])->toBe('Nissan Sunny');
    $own = tablesOf($workspace, $member, false);
    expect([$own['cost_centers'], $own['asset_reminders'], $own['asset_logs'][0]['Transaction ID'], $own['asset_logs'][0]['Car or asset']])->toBe([[], [], $log->transaction_id, 'Nissan Sunny']);
});

it('names the branch and the department of an entry, and lists both', function () {
    $workspace = Tenants::workspace(User::factory()->create(['locale' => 'en']), ['type' => 'business', 'base_currency' => 'EGP']);
    Features::enable($workspace, 'branches', 'departments');
    $member = Tenants::member($workspace);
    [$branch, $sales] = [companyBranch($workspace, data: ['code' => 'DT']), companyDepartment($workspace)];
    $marketing = companyDepartment($workspace, 'Marketing', $sales, $member);
    Transactions::expense($workspace, Accounts::make($workspace), data: ['branch_id' => $branch->id, 'lines' => [['department_id' => $marketing->id]]], as: $member);
    app()->setLocale('en');
    $all = tablesOf($workspace, $workspace->owner, true);
    expect($all['transactions'][0])->toMatchArray(['Branch' => 'Downtown', 'Department' => 'Marketing'])
        ->and($all['branches'])->toBe([['ID' => $branch->id, 'Name' => 'Downtown', 'Code' => 'DT', 'Archived' => 'no']])
        ->and(array_column($all['departments'], 'Under', 'Name'))->toBe(['Sales' => '', 'Marketing' => 'Sales']);
    $own = tablesOf($workspace, $member, false);
    expect($own)->not->toHaveKey('branches')->and(array_column($own['departments'], 'Under', 'Name'))->toBe(['Marketing' => 'Sales'])->and($own['transactions'][0]['Branch'])->toBe('Downtown');
});

it('leaves out what the role does not show', function () {
    $workspace = Tenants::workspace();
    $role = Tenants::role($workspace, 'Only contacts', ['contacts.view', 'contacts.create']);
    $user = Tenants::member($workspace, $role);

    $names = array_keys(copyOf($user));
    expect(collect($names)->map(fn (string $name) => basename($name))->sort()->values()->all())
        ->toBe(['README.txt', 'contacts.csv', 'devices.csv', 'due_payments.csv', 'dues.csv', 'profile.csv', 'workspaces.csv']);
});

it('makes one copy at a time, and a new one replaces the last', function () {
    $user = signedInBrowser();
    Queue::fake();
    fresh()->getJson('/api/v1/me/data-export')->assertOk()->assertContract()->assertExactJson(['data' => null]);
    fresh()->postJson('/api/v1/me/data-export/link')->assertApiError(409, 'export_not_ready')->assertContract();
    fresh()->postJson('/api/v1/me/data-export')->assertStatus(202)->assertJsonPath('data.status', 'queued');
    fresh()->postJson('/api/v1/me/data-export')->assertApiError(409, 'export_running')->assertContract();
    Queue::assertPushed(BuildDataExportJob::class, 1);

    // The worker died. After an hour that counts as failed, and the user can ask again.
    $this->travel(61)->minutes();
    fresh()->getJson('/api/v1/me/data-export')->assertJsonPath('data.status', 'failed');
    fresh()->postJson('/api/v1/me/data-export')->assertStatus(202);
    expect(DataExport::query()->where('user_id', $user->id)->count())->toBe(1);
});

it('says so when the copy could not be made', function () {
    $user = signedInBrowser();
    $export = DataExport::query()->create(['user_id' => $user->id, 'status' => 'queued']);
    (new BuildDataExportJob($export->id))->failed(new RuntimeException('No room'));

    fresh()->getJson('/api/v1/me/data-export')->assertOk()->assertContract()->assertJsonPath('data.status', 'failed');
});

it('makes it after all when the failed task is tried again, also days later', function () {
    $user = signedInBrowser();
    $export = DataExport::query()->create(['user_id' => $user->id, 'status' => 'queued']);
    $job = new BuildDataExportJob($export->id);
    $job->failed(null);
    $this->travel(3)->days();

    // While it is made it is under way again.
    $seen = [];
    User::retrieved(function () use ($export, &$seen): void {
        $seen[] = $export->refresh()->state();
        count($seen) === 1 && throw new RuntimeException('Again');
    });
    expect(fn () => app()->call([$job, 'handle']))->toThrow(RuntimeException::class);
    $job->failed(null);
    expect($export->refresh()->status)->toBe('failed');

    app()->call([$job, 'handle']);
    expect($export->refresh()->status)->toBe('ready')->and(array_slice($seen, 0, 2))->toBe(['queued', 'queued']);
    Notification::assertSentToTimes($user, DataExportReady::class, 1);
    // One that is ready is not made again.
    app()->call([$job, 'handle']);
    Notification::assertSentToTimes($user, DataExportReady::class, 1);
});

it('says nothing of a copy that another one replaced while it was made', function () {
    $user = signedInBrowser();
    $export = DataExport::query()->create(['user_id' => $user->id, 'status' => 'queued']);
    User::retrieved(fn () => DataExport::query()->delete());
    app()->call([new BuildDataExportJob($export->id), 'handle']);
    Notification::assertNothingSent();
    expect(Storage::disk('local')->allFiles('exports'))->toBe([]);
});

it('is limited to three an hour', function () {
    signedInBrowser();
    foreach ([1, 2, 3] as $ignored) {
        fresh()->postJson('/api/v1/me/data-export')->assertStatus(202);
    }
    expect(Storage::disk('local')->allFiles('exports'))->toHaveCount(1);
    fresh()->postJson('/api/v1/me/data-export')->assertStatus(429)->assertContract();
});

it('opens only with a whole link, for a few minutes, while the account is there', function () {
    $user = signedInBrowser();
    fresh()->postJson('/api/v1/me/data-export')->assertStatus(202);
    $url = fresh()->postJson('/api/v1/me/data-export/link')->json('data.url');
    $id = DataExport::query()->sole()->id;

    fresh()->getJson("/api/v1/data-exports/{$id}/download")->assertApiError(403, 'forbidden')->assertContract();
    fresh()->getJson($url.'x')->assertStatus(403);
    fresh()->get($url)->assertOk();
    $user->delete();
    fresh()->getJson($url)->assertApiError(404, 'not_found')->assertContract();
    $user->restore();
    $this->travel(6)->minutes();
    fresh()->getJson($url)->assertStatus(403);
});

it('deletes the file after seven days', function () {
    signedInBrowser();
    fresh()->postJson('/api/v1/me/data-export')->assertStatus(202);
    $this->travel(8)->days();
    fresh()->getJson('/api/v1/me/data-export')->assertJsonPath('data.status', 'expired');
    fresh()->postJson('/api/v1/me/data-export/link')->assertApiError(409, 'export_not_ready');

    $this->artisan('account:purge')->assertSuccessful();
    expect(Storage::disk('local')->allFiles('exports'))->toBe([])->and(DataExport::query()->count())->toBe(0);
});

it('writes amounts with the digits of the currency', function (int $minor, int $unit, string $text) {
    expect(Csv::amount($minor, $unit))->toBe($text);
})->with([[1050, 2, '10.50'], [-5, 2, '-0.05'], [0, 2, '0.00'], [1050, 3, '1.050'], [1050, 0, '1050'], [-1050, 0, '-1050']]);
