<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Contacts\Actions\SaveContact;
use App\Modules\Dashboard\Support\WidgetSource;
use App\Modules\Dashboard\Support\WidgetSources;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Contracts\ContractRepository;
use App\Modules\Kernel\Contracts\SchemaValidator;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Modules\Manifest;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;

beforeEach(function () {
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    // On from the start, and with widgets of their own tests.
    Features::disable($this->workspace, 'budgets', 'goals', 'planning', 'forecast');
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
    $this->widgets = fn (string $query = '', $user = null): array => ($this->client)($user)->getJson('/api/v1/dashboard'.$query)->assertOk()->assertContract()->json('widgets');
    // Widgets of a module that comes later.
    $this->module = fn (array $widgets, string $key = 'fx_later') => Features::register(Manifest::fromArray([
        'key' => $key, 'permissions' => ["{$key}.view", "{$key}.manage"],
        'widgets' => array_map(fn (string $widget, string $may) => ['key' => $widget, 'size' => 'sm', 'permission' => "{$key}.{$may}"], array_keys($widgets), $widgets),
    ], __DIR__, 'App\\Modules\\Dashboard\\Tests'));
});

/** A source whose data the test decides. */
function sourceOf(Closure $data): string
{
    $source = new class($data) implements WidgetSource
    {
        public function __construct(private readonly Closure $data) {}

        public function data(): mixed
        {
            return ($this->data)();
        }
    };
    // Each has the same class, so each gets a name of its own.
    app()->instance($name = 'fx_source_'.spl_object_id($data), $source);

    return $name;
}

it('has the widgets of the capabilities, in the order of the member', function () {
    $keys = fn ($user = null) => array_column(($this->client)($user)->getJson('/api/v1/me/capabilities')->assertOk()->json('widgets'), 'key');
    expect(array_column(($this->widgets)(), 'key'))->toBe($keys())->toEqualCanonicalizing(['upcoming', 'account_balances', 'dues_receivable', 'dues_payable', 'recent_transactions', 'month_summary', 'top_categories', 'people_balances']);

    ($this->client)()->putJson('/api/v1/me/ui-prefs', ['dashboard_layout' => ['order' => ['top_categories', 'gone', 'recent_transactions'], 'hidden' => ['month_summary']]])->assertOk();
    expect(array_column(($this->widgets)(), 'key'))->toBe($keys())->toBe(['top_categories', 'recent_transactions', 'account_balances', 'dues_receivable', 'dues_payable', 'people_balances', 'upcoming']);

    // Everybody has their own order, and only what their role allows.
    expect(array_column(($this->widgets)('', Tenants::member($this->workspace, Role::VIEWER)), 'key'))->toContain('month_summary');
    $clerk = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Clerk', ['transactions.view']));
    expect(array_column(($this->widgets)('', $clerk), 'key'))->toBe(['recent_transactions']);
    $nobody = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Notes', ['contacts.view']));
    expect(($this->widgets)('', $nobody))->toBe([]);
});

it('answers only the widgets that are asked for', function () {
    ($this->client)()->putJson('/api/v1/me/ui-prefs', ['dashboard_layout' => ['order' => ['top_categories'], 'hidden' => ['month_summary']]])->assertOk();
    expect(array_column(($this->widgets)('?keys=recent_transactions,top_categories,month_summary,unknown,top_categories'), 'key'))->toBe(['top_categories', 'recent_transactions'])
        ->and(($this->widgets)('?keys=unknown'))->toBe([])->and(($this->widgets)('?keys='))->toHaveCount(7);
    foreach (['keys[]=top_categories', 'keys=a,,b', 'keys=a%20b', 'keys='.str_repeat('a', 2001)] as $query) {
        ($this->client)()->getJson('/api/v1/dashboard?'.$query)->assertValidationFailed(['keys'])->assertContract();
    }
});

it('gives the two widgets of the ledger what their lists answer', function () {
    $member = Tenants::member($this->workspace);
    $account = Accounts::make($this->workspace, openingBalance: 5000);
    $old = Accounts::make($this->workspace, openingBalance: 70);
    $mine = Accounts::make($this->workspace, ['visibility' => 'private'], 900, $member);
    ($this->client)()->postJson("/api/v1/accounts/{$old->id}/archive")->assertOk();
    foreach (range(1, 6) as $n) {
        Transactions::expense($this->workspace, $account, $n, ['status' => $n % 2 === 0 ? 'draft' : 'posted']);
    }
    $void = Transactions::expense($this->workspace, $account, 7);
    ($this->client)()->postJson("/api/v1/transactions/{$void->id}/void", ['reason' => 'x'])->assertOk();
    Transactions::expense($this->workspace, $mine, 800, as: $member);

    foreach ([$this->workspace->owner, $member] as $user) {
        [$accounts, $transactions] = array_column(($this->widgets)('?keys=account_balances,recent_transactions', $user), 'data');
        expect($accounts)->toBe(($this->client)($user)->getJson('/api/v1/accounts?filter[is_archived]=false')->assertOk()->json())
            ->and($transactions)->toBe(($this->client)($user)->getJson('/api/v1/transactions?limit=5')->assertOk()->json())
            ->and($transactions['data'])->toHaveCount(5)
            ->and($transactions['meta']['totals']['expense']['amount'])->toBe($user->is($member) ? 809 : 9);
        $next = ($this->client)($user)->getJson('/api/v1/transactions?cursor='.$transactions['meta']['next_cursor'])->assertOk()->json('data');
        expect($next)->toHaveCount($user->is($member) ? 2 : 1);
        $validator = new SchemaValidator(app(ContractRepository::class));
        foreach (['DashboardAccountBalances' => $accounts, 'DashboardRecentTransactions' => $transactions] as $schema => $data) {
            expect($validator->validate(json_decode(json_encode($data)), ['$ref' => "#/components/schemas/{$schema}"]))->toBe([]);
        }
    }
});

it('says what is owed each way and what of it is late', function () {
    Carbon::setTestNow('2027-01-15 10:00:00');
    $client = Tenants::within($this->workspace, fn () => app(SaveContact::class)->handle(null, ['name' => 'Studio', 'is_client' => true]), as: $this->workspace->owner);
    $owes = fn (string $direction, int $amount, ?string $day, string $currency = 'EGP') => ($this->client)()->postJson('/api/v1/dues', [
        'contact_id' => $client->id, 'direction' => $direction, 'title' => 'Work', 'amount' => ['amount' => $amount, 'currency' => $currency], 'due_on' => $day,
    ])->assertCreated()->json('data.id');
    $owes('receivable', 50000, '2027-01-14');
    $owes('receivable', 30000, '2027-01-15');
    $owes('receivable', 700, null);
    // Without a rate it is in no amount, and named.
    $owes('receivable', 9900, '2027-01-01', 'JPY');
    $owes('payable', 1200, null);
    ($this->client)()->patchJson('/api/v1/dues/'.$owes('payable', 4000, '2027-01-01'), ['is_cancelled' => true])->assertOk();

    $data = array_column(($this->widgets)('?keys=dues_receivable,dues_payable', Tenants::member($this->workspace, Role::VIEWER)), 'data', 'key');
    $egp = fn (int $amount) => ['amount' => $amount, 'currency' => 'EGP'];
    expect($data)->toBe([
        'dues_receivable' => ['remaining' => $egp(80700), 'late' => $egp(50000), 'late_count' => 2, 'is_converted' => false, 'unconverted_currencies' => ['JPY']],
        'dues_payable' => ['remaining' => $egp(1200), 'late' => $egp(0), 'late_count' => 0, 'is_converted' => false, 'unconverted_currencies' => []],
    ]);
    foreach ($data as $widget) {
        expect((new SchemaValidator(app(ContractRepository::class)))->validate(json_decode(json_encode($widget)), ['$ref' => '#/components/schemas/DashboardOpenDues']))->toBe([]);
    }

    // Another workspace has its own.
    $other = Tenants::workspace();
    expect(Tenants::as($this, $other->owner, $other)->getJson('/api/v1/dashboard?keys=dues_receivable')->assertOk()->json('widgets.0.data.late_count'))->toBe(0);
});

it('shows the others when one fails, and writes it down', function () {
    Exceptions::fake();
    ($this->module)(['fx_good' => 'view', 'fx_bad' => 'view', 'fx_refused' => 'view', 'fx_late' => 'view', 'fx_silent' => 'view', 'fx_managed' => 'manage']);
    Features::enable($this->workspace, 'fx_later');
    $sources = app(WidgetSources::class);
    $sources->register('fx_good', sourceOf(fn () => ['list' => [], 'map' => new stdClass, 'n' => 1]));
    $sources->register('fx_bad', sourceOf(fn () => throw new RuntimeException('broken')));
    // Meant for a client, and a fault here all the same.
    $sources->register('fx_refused', sourceOf(fn () => throw ApiException::forbidden()));
    // It fails only while it is written out.
    $sources->register('fx_late', sourceOf(fn () => new class implements JsonSerializable
    {
        public function jsonSerialize(): never
        {
            throw new RuntimeException('late');
        }
    }));

    $viewer = Tenants::member($this->workspace, Role::VIEWER);
    $response = ($this->client)($viewer)->getJson('/api/v1/dashboard')->assertOk()->assertContract();
    $data = array_column($response->json('widgets'), 'data', 'key');
    expect($data)->not->toHaveKey('fx_managed')->and($data['recent_transactions'])->toBeArray()->and($data['fx_good']['n'])->toBe(1)
        ->and([$data['fx_bad'], $data['fx_refused'], $data['fx_late'], $data['fx_silent']])->toBe([null, null, null, null]);
    expect($response->getContent())->toContain('"data":{"list":[],"map":{},"n":1}')->not->toContain('broken');
    Exceptions::assertReportedCount(3);
    Exceptions::assertReported(fn (RuntimeException $e) => str_contains($e->getMessage(), '[fx_bad]') && $e->getPrevious()?->getMessage() === 'broken');
    Exceptions::assertReported(fn (RuntimeException $e) => str_contains($e->getMessage(), '[fx_refused]') && $e->getPrevious() instanceof ApiException);

    // A module that is off has no widgets.
    Features::disable($this->workspace, 'fx_later');
    expect(array_column(($this->widgets)(), 'key'))->not->toContain('fx_good');
});

it('goes on after a source that left the database in a mess', function (Closure $mess) {
    Exceptions::fake();
    ($this->module)(['fx_bad' => 'view', 'fx_next' => 'view']);
    Features::enable($this->workspace, 'fx_later');
    app(WidgetSources::class)->register('fx_bad', sourceOf($mess));
    app(WidgetSources::class)->register('fx_next', sourceOf(fn () => DB::selectOne('select 1 as one')));
    ($this->client)()->putJson('/api/v1/me/ui-prefs', ['dashboard_layout' => ['order' => ['fx_bad', 'fx_next'], 'hidden' => []]])->assertOk();

    $level = DB::transactionLevel();
    $widgets = ($this->widgets)();
    $data = array_column($widgets, 'data', 'key');
    expect(array_column($widgets, 'key'))->toHaveCount(10)->and(array_slice(array_column($widgets, 'key'), 0, 2))->toBe(['fx_bad', 'fx_next'])
        ->and($data['fx_next'])->toBe(['one' => 1])
        ->and(array_filter($data, fn (mixed $one, string $key) => $one === null && $key !== 'fx_bad', ARRAY_FILTER_USE_BOTH))->toBe([])
        ->and(DB::transactionLevel())->toBe($level)->and(Workspace::query()->whereKey($this->workspace->id)->value('name'))->toBe($this->workspace->name);
})->with([
    'a query that failed' => [fn () => DB::select('select * from nothing_of_that_name')],
    'a query that failed, and nobody said so' => [function () {
        try {
            DB::select('select * from nothing_of_that_name');
        } catch (QueryException) {
            return ['fine'];
        }
    }],
    'transactions it left open' => [function () {
        DB::beginTransaction();
        DB::beginTransaction();
        DB::table('workspaces')->update(['name' => 'Changed']);

        return ['fine'];
    }],
    'one it left open with a query that failed' => [function () {
        DB::beginTransaction();
        DB::select('select * from nothing_of_that_name');
    }],
]);

it('has one source for a widget', function () {
    $sources = app(WidgetSources::class);
    $sources->register('fx_one', 'A');
    $sources->register('fx_one', 'A');
    expect(fn () => $sources->register('fx_one', 'B'))->toThrow(LogicException::class);
});

it('leads the navigation', function () {
    expect(($this->client)()->getJson('/api/v1/me/capabilities')->assertOk()->json('nav.0'))->toBe(['key' => 'dashboard', 'route' => '/app', 'icon' => 'home']);
});

it('is for members only, and about their workspace only', function () {
    $this->getJson('/api/v1/dashboard')->assertApiError(401, 'unauthenticated')->assertContract();
    $other = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    Transactions::expense($other, Accounts::make($other, openingBalance: 9000), 400);
    ($this->client)($other->owner)->getJson('/api/v1/dashboard')->assertApiError(403, 'workspace_forbidden')->assertContract();

    RestrictedDatabaseRole::assume();
    $data = array_column(($this->widgets)(), 'data', 'key');
    expect($data['account_balances']['data'])->toBe([])->and($data['recent_transactions']['data'])->toBe([])
        ->and($data['month_summary']['expense']['amount'])->toBe(0)->and($data['top_categories']['categories'])->toBe([]);
});
