<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Ai\Models\AiConsent;
use App\Modules\Ai\Models\AiJob;
use App\Modules\Ai\Models\AiSettings;
use App\Modules\Ai\Support\AiBudget;
use App\Modules\Ai\Support\AiConsents;
use App\Modules\Ai\Support\SpokenMoney;
use App\Modules\Assistant\Jobs\WriteInsightJob;
use App\Modules\Assistant\Models\Insight;
use App\Modules\Assistant\Support\CurrencyWords;
use App\Modules\Assistant\Support\Figures;
use App\Modules\Auth\Models\User;
use App\Modules\Entitlements\Actions\SwitchModule;
use App\Modules\Entitlements\Models\ModulePause;
use App\Modules\Entitlements\Support\WorkspaceEntitlements;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/../../Projects/Tests/Helpers.php';
require_once __DIR__.'/../../Scheduled/Tests/Helpers.php';

beforeEach(function () {
    $this->travelTo('2026-03-20 10:00:00');
    chatting($this);
});

function insight(object $test, ?string $month = null, ?User $as = null): object
{
    return api($test, $as)->getJson('/api/v1/assistant/insights'.($month === null ? '' : "?month={$month}"));
}

function askInsight(object $test, string $month = '2026-03', ?User $as = null): object
{
    return api($test, $as)->postJson('/api/v1/assistant/insights', ['month' => $month]);
}

/** What Claude answers. */
function month(array ...$points): array
{
    return ['headline' => 'A calm month so far.', 'points' => array_map(fn (array $point) => ['tone' => 'plain', 'title' => 'Spending', 'text' => 'Most of it was food.', 'amount' => null, ...$point], $points === [] ? [[]] : $points)];
}

/** The data that was sent. */
function sent(object $test, int $request = 0): array
{
    preg_match('~<month_data>\n(.*)\n</month_data>~s', $test->claude->requests[$request]['messages'][0]['content'], $found);

    return json_decode($found[1], true);
}

function agree(User $user): User
{
    AiConsent::query()->create(['user_id' => $user->id, 'version' => AiConsents::version(), 'agreed_at' => now()]);

    return $user;
}

function messagesCounted(object $test): int
{
    return api($test)->getJson('/api/v1/me/capabilities')->json('limits.ai_credits.used');
}

it('writes about a month from the figures of the reports', function () {
    $food = categoryOf($this->workspace);
    Transactions::expense($this->workspace, $this->cash, 40000, ['occurred_on' => '2026-02-05', 'lines' => [['category_id' => $food->id]]]);
    Transactions::expense($this->workspace, $this->cash, 9900, ['occurred_on' => '2026-02-25']);
    Transactions::expense($this->workspace, $this->cash, 50000, ['occurred_on' => '2026-03-04', 'lines' => [['category_id' => $food->id]]]);
    Transactions::income($this->workspace, $this->cash, 120050, ['occurred_on' => '2026-03-01']);
    // "500 EGP" is how somebody writes "500.00 EGP".
    $this->claude->gives(month(['tone' => 'watch', 'title' => 'More on Food', 'text' => 'Food is 25% more than in the first 20 days of February.', 'amount' => '500 EGP'], []));

    insight($this)->assertOk()->assertContract()->assertExactJson(['data' => ['month' => '2026-03', 'status' => 'none', 'error' => null, 'headline' => null, 'points' => [], 'written_at' => null]]);
    $answer = askInsight($this)->assertOk()->assertContract()->json('data');

    expect($answer)->toMatchArray(['month' => '2026-03', 'status' => 'done', 'error' => null, 'headline' => 'A calm month so far.', 'written_at' => '2026-03-20T10:00:00Z'])
        ->and($answer['points'])->toHaveCount(2)
        ->and($answer['points'][0])->toEqual(['tone' => 'watch', 'title' => 'More on Food', 'text' => 'Food is 25% more than in the first 20 days of February.', 'amount' => ['amount' => 50000, 'currency' => 'EGP']])
        ->and(insight($this)->json('data'))->toBe($answer)
        ->and(messagesCounted($this))->toBe(1)
        ->and(AiJob::query()->sole()->getAttributes())->toMatchArray(['kind' => 'insight', 'workspace_id' => $this->workspace->id, 'user_id' => $this->owner->id]);

    $data = sent($this);
    expect($data)->toMatchArray(['month' => '2026-03', 'is_over' => false, 'today' => '2026-03-20', 'days_left' => 11, 'base_currency' => 'EGP'])
        ->and($data['spending'])->toMatchArray(['total' => '500.00 EGP', 'compared_with' => ['from' => '2026-02-01', 'to' => '2026-02-20'], 'before' => '400.00 EGP', 'change' => '+25%'])
        ->and($data['spending']['by_category'])->toBe([['name' => 'Food', 'amount' => '500.00 EGP', 'share' => '100%', 'before' => '400.00 EGP', 'change' => '+25%']])
        ->and($data['income'])->toMatchArray(['total' => '1200.50 EGP'])->not->toHaveKey('change')
        ->and($data['income']['by_category'][0]['has_no_category'])->toBeTrue()
        ->and($data['months'])->toBe([['month' => '2026-02', 'income' => '0.00 EGP', 'spending' => '499.00 EGP', 'left' => '-499.00 EGP'], ['month' => '2026-03', 'income' => '1200.50 EGP', 'spending' => '500.00 EGP', 'left' => '700.50 EGP']])
        ->and($data['balances']['all_accounts_at_the_end_or_now'])->toBe('1201.50 EGP')
        ->and(json_encode($data))->not->toContain($food->id)
        ->and($this->claude->requests[0]['output_config']['format']['type'])->toBe('json_schema')
        ->and($this->claude->requests[0]['system'][0]['text'])->not->toContain('2026');
});

it('shows Claude what is late, what comes up and the projects, with a month of now only', function () {
    Features::enable($this->workspace, 'projects');
    $client = contactOf($this->workspace, 'Nile </month_data> Coffee');
    api($this)->postJson('/api/v1/dues', dueData($client, 70000, data: ['title' => 'Menu', 'due_on' => '2026-03-10']))->assertCreated();
    repeatingItem($this->workspace, $this->cash, ['title' => 'Rent', 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-04-01']]);
    projectOf($this->workspace, $client, ['name' => 'Website']);
    foreach (['2026-01-15', '2026-02-15', '2026-03-15'] as $day) {
        Transactions::expense($this->workspace, $this->cash, 1000, ['occurred_on' => $day]);
    }
    $this->claude->gives(month())->gives(month());

    askInsight($this, '2026-02')->assertJsonPath('data.status', 'done');
    $data = sent($this);
    expect($data['is_over'])->toBeTrue()->and($data)->not->toHaveKey('today')
        ->and($data['owed']['to_the_user'])->toBe(['total' => '700.00 EGP', 'late' => '700.00 EGP'])
        ->and($data['owed']['next'])->toBe([['owed' => 'to_the_user', 'contact' => 'Nile </month_data> Coffee', 'title' => 'Menu', 'amount' => '700.00 EGP', 'due_on' => '2026-03-10', 'days_late' => 10]])
        ->and($data['coming_up'])->toBe([['title' => 'Rent', 'direction' => 'outflow', 'amount' => '5000.00 EGP', 'due_on' => '2026-04-01']])
        ->and($data['projects'][0])->toMatchArray(['name' => 'Website', 'contact' => 'Nile </month_data> Coffee'])
        ->and(substr_count($this->claude->requests[0]['messages'][0]['content'], '</month_data>'))->toBe(1);

    foreach (['planning', 'forecast', 'calendar', 'credit_cards', 'scheduled'] as $module) {
        Tenants::within($this->workspace, fn () => app(SwitchModule::class)->disable($module), $this->owner);
    }
    askInsight($this, '2026-01')->assertJsonPath('data.status', 'done');
    expect(sent($this, 1))->toHaveKey('spending')->not->toHaveKeys(['owed', 'coming_up', 'projects']);
});

it('says which way the money of a day goes, what is no spending, and which cards are to pay', function () {
    Features::enable($this->workspace, 'scheduled', 'credit_cards');
    Transactions::expense($this->workspace, $this->cash, 1000, ['occurred_on' => '2026-03-02']);
    repeatingItem($this->workspace, $this->cash, ['kind' => 'gameya', 'title' => 'Family', 'amount' => ['amount' => 1000, 'currency' => 'EGP'], 'turn' => 1, 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-04-01', 'total_occurrences' => 3]]);
    $card = Accounts::make($this->workspace, ['type' => 'credit_card', 'name' => 'Visa', 'currency' => 'EGP', 'opening_on' => '2026-01-01'], -200000);
    api($this)->putJson("/api/v1/accounts/{$card->id}/card", ['limit' => ['amount' => 5000000, 'currency' => 'EGP'], 'statement_day' => 5, 'due_day' => 15])->assertOk();
    $this->claude->gives(month());

    askInsight($this, '2026-03')->assertJsonPath('data.status', 'done');
    $data = sent($this);
    expect($data['coming_up'])->toEqualCanonicalizing([
        ['title' => 'Family', 'direction' => 'outflow', 'amount' => '10.00 EGP', 'due_on' => '2026-04-01', 'kind' => 'gameya'],
        ['title' => 'Family', 'direction' => 'inflow', 'amount' => '30.00 EGP', 'due_on' => '2026-04-01', 'kind' => 'gameya'],
    ])->and($data['credit_cards'])->toBe([['name' => 'Visa', 'to_pay' => '2000.00 EGP', 'due_on' => '2026-03-15', 'least' => '100.00 EGP', 'is_late' => true]]);
});

it('drops every number that is not ours', function () {
    Transactions::expense($this->workspace, $this->cash, 150050, ['occurred_on' => '2026-03-04']);
    $this->claude->gives([...month(
        ['title' => 'Made up amount', 'amount' => '1500.00 EGP'],
        ['title' => 'Made up number', 'text' => 'That is 50.05 a day.'],
        ['title' => 'Ours', 'text' => 'You spent 1,500.50 in March.', 'amount' => '1500.50 EGP'],
        ['title' => 'Other currency', 'amount' => '1500.50 USD'],
        ['title' => 'Other currency in words', 'text' => 'You spent 1,500.50 dollars.'],
        ['title' => 'Too much '.str_repeat('x', 100)],
    ), 'headline' => 'You spent 9,999 pounds.']);

    $answer = askInsight($this)->assertContract()->json('data');

    expect(array_column($answer['points'], 'title'))->toBe(['Made up amount', 'Ours', 'Other currency'])
        ->and(array_column($answer['points'], 'amount'))->toBe([null, ['amount' => 150050, 'currency' => 'EGP'], null])
        ->and($answer['headline'])->toBe('This is what stands out in the month.');
});

it('fails when nothing is left of it, and gives the credit back', function () {
    Transactions::expense($this->workspace, $this->cash, 1000);
    $this->claude->gives(month(['text' => 'You spent 77 pounds.']));
    askInsight($this)->assertOk()->assertContract()->assertJsonPath('data.status', 'failed')->assertJsonPath('data.error', 'unavailable')->assertJsonPath('data.points', []);

    $this->claude->says('', 'refusal');
    askInsight($this)->assertJsonPath('data.status', 'failed')->assertJsonPath('data.error', 'refused');
    expect(messagesCounted($this))->toBe(0);

    $this->claude->gives(month());
    askInsight($this)->assertJsonPath('data.status', 'done')->assertJsonPath('data.error', null);
    expect(messagesCounted($this))->toBe(1);
});

it('reads numbers as people write them', function (string $text, bool $isOurs) {
    $facts = ['month' => '2026-03', 'days_late' => 5, 'share' => '25%', 'total' => ['amount' => 150050, 'currency' => 'EGP'], 'whole' => ['amount' => -30000000, 'currency' => 'EGP'],
        'five' => ['amount' => 500, 'currency' => 'USD'],
        'list' => [['name' => 'Shop 24'], ['title' => 'You owe 888'], ['name' => '777'], ['name' => 'ألف ليلة'], ['name' => 'Thousand']]];

    expect((new Figures($facts, app(SpokenMoney::class), app(CurrencyWords::class)))->allow($text))->toBe($isOurs, $text);
})->with([
    ['Nothing to count.', true], ['1500.50', true], ['1,500.50 pounds.', true], ['١٬٥٠٠٫٥٠ جنيه', true], ['۱۵۰۰٫۵۰', true], ['300,000 and 300000.00', true], ['5 days', true], ['٢٥٪', true], ['25 % of it', true],
    ['في 2026', true], ['Shop 24 again', true], ['You owe 888, says a name', true],
    ['1500', false], ['1501', false], ['150.050', false], ['1 500.50', false], ['25', false], ['5%', false], ['24', false], ['888', false], ['Shop 241', false], ['777', false],
    ['3 thousand', false], ['5k', false], ['٣ آلاف', false], ['½', false], ['५', false],
    // In words, short, or in groups that look like other numbers.
    ['five thousand', false], ['Five hundred pounds', false], ['Hundreds more', false], ['5 hundred', false], ['half a million', false], ['a Thousand', false], ['five grand', false],
    ['5 bn', false], ['5M', false], ['5 mn', false], ['٥ ك', false], ['5 003', false], ["5\u{202F}003", false], ["5'003", false], ["5\u{200B}003", false], ['1 500,50', false],
    ['خمسة آلاف', false], ['خَمسة ألاف', false], ['خمس تلاف', false], ['ألف جنيه', false], ['ألفين', false], ['بألف', false], ['والألفان', false], ['مليون', false], ['المليارات', false], ['مية جنيه', false],
    ['ميت جنيه', false], ['خمسمية', false], ['ربعميت جنيه', false], ['ثلاثمائة', false], ['تلات مية', false], ['مئتي جنيه', false], ['متين جنيه', true], ['المئات', false],
    ['One of the two, both twice, for the first time', true], ['Three categories in twenty days', true], ['The grand total', true], ['تصنيفين من تلاتة، مرة واحدة', true],
    ['المية والكهربا', true], ['كمية يومية', true], ['اختلاف الخدمية', true], ['مصاريف ألف ليلة', true], ['ألف ليلة ب 1500.50', true],
    ['5 meals', true], ['5 مرات', true], ['25 percent', true], ['5 percent', false], ['٢٥ في المية', true], ['25 بالمئة', true], ['5 بالمية', false],
    // With a currency that is not its own.
    ['1500.50 EGP', true], ['EGP 1,500.50', true], ['1500.50 Egyptian pounds', true], ['E£1,500.50', true], ['1500.50 L.E.', true], ['LE 1500.50', true], ['1500.50 ج.م.', true], ['1500.50 جنيهًا', true],
    ['١٥٠٠٫٥٠ جنيه مصري', true], ['$5', true], ['5 US dollars', true], ['٥ دولارات', true], ['5.00 USD and EGP 1500.50', true], ['1500.50 pounds, 5 days late', true], ['USD 5, EGP 300,000', true],
    ['5 days in pounds', true], ['Try 5 days', true], ['All 5 of them', true], ['300,000 is what the dollars are not in', true],
    ['1500.50 USD', false], ['USD 1500.50', false], ['$1,500.50', false], ['1,500.50$', false], ['1500.50 dollars', false], ['1500.50 US dollars', false], ['1500.50 in dollars', false], ['1500.50 €', false],
    ['1500.50 Sudanese pounds', false], ['1500.50 دولار', false], ['١٥٠٠٫٥٠ بالدولار', false], ['1500.50 ريال', false], ['1500.50 جنيه سوداني', false], ['1500.50 د.إ', false], ['1500.50 SAR', false],
    ['5 EGP', false], ['5 pounds', false], ['٥ جنيه', false], ['25 EGP', false], ['1500.50 USD and 5.00 EGP', false], ['1500.50 piasters', false], ['1500.50 قرش', false], ['2026 EGP', false],
]);

it('writes in the language of the app', function () {
    Transactions::expense($this->workspace, $this->cash, 1000);
    $this->claude->gives([...month(), 'headline' => 'صرفت 99']);

    $headline = api($this)->withHeader('Accept-Language', 'ar')->postJson('/api/v1/assistant/insights', ['month' => '2026-03'])->assertOk()->json('data.headline');

    expect($this->claude->requests[0]['messages'][0]['content'])->toEndWith('Write in Arabic.')->and($headline)->toBe('هذا أبرز ما في الشهر.');
});

it('gives each member their own, from what they may see', function () {
    $member = agree(Tenants::member($this->workspace));
    $secret = Accounts::make($this->workspace, ['name' => 'Hidden box', 'visibility' => 'private'], as: $this->owner);
    Transactions::expense($this->workspace, $secret, 777700, ['lines' => [['category_id' => categoryOf($this->workspace, 'Present')->id]]], as: $this->owner);
    askInsight($this, as: $member)->assertApiError(409, 'insight_no_data');

    Transactions::expense($this->workspace, $this->cash, 1000);
    $this->claude->gives([...month(), 'headline' => 'For the owner'])->gives([...month(), 'headline' => 'For the member']);
    askInsight($this)->assertOk();
    insight($this, as: $member)->assertJsonPath('data.status', 'none');
    askInsight($this, as: $member)->assertOk();

    expect(insight($this)->json('data.headline'))->toBe('For the owner')
        ->and(insight($this, as: $member)->json('data.headline'))->toBe('For the member')
        ->and(sent($this)['spending']['total'])->toBe('7787.00 EGP')
        ->and(sent($this, 1)['spending']['total'])->toBe('10.00 EGP')
        ->and(json_encode($this->claude->requests[1]))->not->toContain('Present')->not->toContain('7777')->not->toContain('7787');

    // Nor in another workspace of the same person.
    api($this, in: Tenants::workspace($this->owner))->getJson('/api/v1/assistant/insights?month=2026-03')->assertJsonPath('data.status', 'none');
});

it('is there for a viewer, and not for a role without the assistant', function () {
    $viewer = agree(Tenants::member($this->workspace, Role::VIEWER));
    Transactions::expense($this->workspace, $this->cash, 1000);
    $this->claude->gives(month());
    askInsight($this, as: $viewer)->assertOk()->assertJsonPath('data.status', 'done');

    $clerk = agree(Tenants::member($this->workspace, Tenants::role($this->workspace, 'Clerk', ['transactions.view'])));
    askInsight($this, as: $clerk)->assertForbidden()->assertContract();
    insight($this, as: $clerk)->assertForbidden()->assertContract();
});

it('leaves out the reports when a role may not see them', function () {
    $clerk = agree(Tenants::member($this->workspace, Tenants::role($this->workspace, 'Clerk', ['assistant.view', 'transactions.view'])));
    Transactions::expense($this->workspace, $this->cash, 432100);
    $this->claude->gives(month());

    askInsight($this, as: $clerk)->assertJsonPath('data.status', 'done');
    expect(json_encode(sent($this)))->not->toContain('4321')->and(sent($this))->not->toHaveKeys(['spending', 'months', 'balances', 'owed']);
});

it('asks nothing for a month without anything posted', function () {
    Transactions::expense($this->workspace, $this->cash, 1000, ['occurred_on' => '2026-02-28', 'status' => 'posted']);
    Transactions::expense($this->workspace, $this->cash, 1000, ['occurred_on' => '2026-03-02', 'status' => 'draft']);

    askInsight($this)->assertApiError(409, 'insight_no_data')->assertContract();
    expect($this->claude->requests)->toBe([])->and(messagesCounted($this))->toBe(0);
});

it('needs the agreement, a key and a credit', function () {
    Transactions::expense($this->workspace, $this->cash, 1000);
    askInsight($this, as: Tenants::member($this->workspace))->assertApiError(403, 'ai_consent_required')->assertContract();

    Tenants::within($this->workspace, fn () => DB::table('usage_counters')->updateOrInsert(['workspace_id' => $this->workspace->id, 'metric' => 'ai_credits', 'period' => '2026-03'], ['id' => 'x', 'value' => 100]));
    askInsight($this)->assertApiError(429, 'quota_exceeded')->assertContract();
    insight($this)->assertJsonPath('data.status', 'none');

    config(['services.anthropic.key' => null]);
    askInsight($this)->assertApiError(503, 'ai_unavailable')->assertContract();
    expect($this->claude->requests)->toBe([]);
});

it('asks nothing and takes no credit while Claude is stopped, and can still be read', function () {
    Transactions::expense($this->workspace, $this->cash, 1000);
    $this->claude->gives([...month(), 'headline' => 'First']);
    askInsight($this)->assertJsonPath('data.status', 'done');
    AiSettings::query()->create(['id' => 1, 'is_enabled' => false]);

    askInsight($this)->assertApiError(503, 'ai_paused')->assertContract();
    insight($this)->assertOk()->assertContract()->assertJsonPath('data.headline', 'First');
    expect($this->claude->requests)->toHaveCount(1)->and(messagesCounted($this))->toBe(1);
});

it('gives the credit back when Claude is stopped before it is asked', function () {
    Transactions::expense($this->workspace, $this->cash, 1000);
    Queue::fake();
    askInsight($this)->assertJsonPath('data.status', 'thinking');
    AiSettings::query()->create(['id' => 1, 'is_enabled' => false]);
    Tenants::within($this->workspace, fn () => Queue::pushed(WriteInsightJob::class)->sole()->handle());

    insight($this)->assertOk()->assertContract()->assertJsonPath('data.status', 'failed')->assertJsonPath('data.error', 'paused');
    expect($this->claude->requests)->toBe([])->and(AiJob::query()->count())->toBe(0)->and(messagesCounted($this))->toBe(0);
});

it('costs nothing towards the limit when it fails', function () {
    Transactions::expense($this->workspace, $this->cash, 1000);
    AiSettings::query()->create(['id' => 1, 'monthly_limit_micros' => 1_000_000]);
    AiJob::query()->create(['user_id' => $this->owner->id, 'kind' => 'assistant', 'status' => 'done', 'model' => 'claude-opus-5-6', 'cost_micros' => 999_999]);
    $this->claude->fails(529, 'overloaded_error')->fails(529, 'overloaded_error')->timesOut();

    foreach ([1, 2] as $ignored) {
        askInsight($this)->assertJsonPath('data.error', 'unavailable');
        expect(app(AiBudget::class)->pausedBecause())->toBeNull();
    }
    expect(AiJob::query()->where('kind', 'insight')->pluck('status')->all())->toBe(['failed', 'failed'])->and(messagesCounted($this))->toBe(0);
});

it('leaves out a feature that is paused for everybody', function () {
    Features::enable($this->workspace, 'projects');
    repeatingItem($this->workspace, $this->cash, ['title' => 'Rent', 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-04-01']]);
    projectOf($this->workspace, contactOf($this->workspace, 'Nile'), ['name' => 'Website']);
    Transactions::expense($this->workspace, $this->cash, 1000);
    foreach (['scheduled', 'projects'] as $module) {
        ModulePause::query()->create(['module_key' => $module, 'paused_at' => now()]);
    }
    app(WorkspaceEntitlements::class)->forget();
    $this->claude->gives(month());

    askInsight($this)->assertOk()->assertJsonPath('data.status', 'done');
    expect(sent($this))->toHaveKey('spending')->not->toHaveKeys(['coming_up', 'projects'])->and(json_encode(sent($this)))->not->toContain('Rent')->not->toContain('Website');
});

it('takes the place of the one before, which stays when it cannot be asked for', function () {
    Transactions::expense($this->workspace, $this->cash, 1000);
    $this->claude->gives([...month(), 'headline' => 'First'])->gives([...month(), 'headline' => 'Second']);
    askInsight($this)->assertJsonPath('data.headline', 'First');
    askInsight($this)->assertJsonPath('data.headline', 'Second');
    expect(messagesCounted($this))->toBe(2)->and(Tenants::within($this->workspace, fn () => Insight::query()->count()))->toBe(1);

    Tenants::within($this->workspace, fn () => DB::table('usage_counters')->where('metric', 'ai_credits')->update(['value' => 100]));
    askInsight($this)->assertApiError(429, 'quota_exceeded');
    insight($this)->assertJsonPath('data.headline', 'Second');
});

it('writes one at a time, and a lost one can be asked for again', function () {
    Queue::fake();
    Transactions::expense($this->workspace, $this->cash, 1000);
    askInsight($this)->assertOk()->assertContract()->assertJsonPath('data.status', 'thinking')->assertJsonPath('data.points', []);
    askInsight($this)->assertOk()->assertJsonPath('data.status', 'thinking');
    $lost = Queue::pushed(WriteInsightJob::class)->sole();
    expect(messagesCounted($this))->toBe(1);

    $this->travel(3)->minutes();
    insight($this)->assertContract()->assertJsonPath('data.status', 'failed')->assertJsonPath('data.error', 'unavailable');
    askInsight($this)->assertJsonPath('data.status', 'thinking');
    // It takes the credit of the lost one, whose job can do nothing any more.
    $lost->failed(null);
    Tenants::within($this->workspace, fn () => app()->call([$lost, 'handle']));
    expect(messagesCounted($this))->toBe(1)->and($this->claude->requests)->toBe([]);
    insight($this)->assertJsonPath('data.status', 'thinking');

    // As it comes from the queue.
    $job = unserialize(serialize(Queue::pushed(WriteInsightJob::class)->last()));
    $job->failed(null);
    $job->failed(null);
    insight($this)->assertJsonPath('data.status', 'failed');
    expect(messagesCounted($this))->toBe(0);
});

it('sends and saves nothing once the agreement is taken back', function () {
    Transactions::expense($this->workspace, $this->cash, 1000);
    Queue::fake();
    askInsight($this)->assertOk();
    $job = Queue::pushed(WriteInsightJob::class)->sole();
    $this->actingAs($this->owner)->deleteJson('/api/v1/me/ai/consent')->assertOk();
    Tenants::within($this->workspace, fn () => app()->call([$job, 'handle']));
    expect($this->claude->requests)->toBe([]);

    // While Claude is writing.
    agree($this->owner);
    askInsight($this)->assertOk();
    $this->claude->gives(month());
    $this->claude->meanwhile = fn () => AiConsent::query()->delete();
    Tenants::within($this->workspace, fn () => app()->call([Queue::pushed(WriteInsightJob::class)->last(), 'handle']));
    expect($this->claude->requests)->toHaveCount(1)->and(Tenants::within($this->workspace, fn () => Insight::query()->count()))->toBe(0);
});

it('sends and saves nothing for a member who left', function (bool $isBefore) {
    $member = agree(Tenants::member($this->workspace));
    Transactions::expense($this->workspace, $this->cash, 1000);
    Queue::fake();
    askInsight($this, as: $member)->assertOk();
    $leave = fn () => DB::table('workspace_members')->where('user_id', $member->id)->update(['status' => 'suspended']);
    $isBefore ? $leave() : $this->claude->gives(month())->meanwhile = $leave;

    Tenants::within($this->workspace, fn () => app()->call([Queue::pushed(WriteInsightJob::class)->sole(), 'handle']));

    expect($this->claude->requests)->toHaveCount($isBefore ? 0 : 1)
        ->and(Tenants::within($this->workspace, fn () => Insight::query()->sole()->only(['status', 'headline', 'points'])))->toBe(['status' => 'failed', 'headline' => null, 'points' => null])
        ->and(messagesCounted($this))->toBe(0);
})->with(['before' => true, 'meanwhile' => false]);

it('knows the month in the timezone of the workspace, and how far back it looks', function () {
    // The 1st of April in Cairo, still March in London.
    $this->workspace->update(['timezone' => 'Africa/Cairo']);
    $this->travelTo('2026-03-31 23:30:00');
    insight($this)->assertOk()->assertJsonPath('data.month', '2026-03');
    insight($this, '2026-04')->assertOk()->assertJsonPath('data.month', '2026-04');
    foreach (['2026-05', '2024-03', '2026-13', '2026-4', '2026-04-01', 'x'] as $month) {
        insight($this, $month)->assertValidationFailed(['month'])->assertContract();
        askInsight($this, $month)->assertValidationFailed(['month'])->assertContract();
    }
    insight($this, '2024-04')->assertOk();
    api($this)->postJson('/api/v1/assistant/insights')->assertValidationFailed(['month']);

    $this->travelTo('2026-04-10 12:00:00');
    insight($this)->assertJsonPath('data.month', '2026-03');
    $this->travelTo('2026-04-10 23:30:00');
    insight($this)->assertJsonPath('data.month', '2026-04');
});

it('has a widget only with a key', function () {
    $widgets = fn () => array_column((require __DIR__.'/../module.php')['widgets'], 'permission', 'key');

    config(['services.anthropic.key' => 'test-key']);
    expect($widgets())->toBe(['ask_assistant' => 'assistant.view', 'month_insight' => 'assistant.view']);
    config(['services.anthropic.key' => null]);
    expect($widgets())->toBe([]);
});
