<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    Features::enable($this->workspace, 'projects');
    $this->contact = contactOf($this->workspace);
    $this->project = projectOf($this->workspace, $this->contact);
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
    $this->numbers = fn (string $path, $user = null): array => ($this->client)($user)->getJson("/api/v1/projects/{$path}")->assertOk()->assertContract()->json('data');
});

it('adds up what the member may see, in the base currency', function () {
    Rates::feed(now()->toDateString(), ['EGP' => '50']);
    $member = Tenants::member($this->workspace, 'admin');
    [$shared, $dollars, $private] = [Accounts::make($this->workspace, [], 100000), Accounts::make($this->workspace, ['currency' => 'USD'], 100000), Accounts::make($this->workspace, ['visibility' => 'private'], 100000, $member)];
    $on = ['lines' => [['project_id' => $this->project->id]]];
    Transactions::income($this->workspace, $shared, 9000, $on);
    Transactions::income($this->workspace, $dollars, 100, $on);
    // A line of it only.
    Transactions::expense($this->workspace, $shared, 1000, ['lines' => [['amount' => Money::of(300, 'EGP'), 'project_id' => $this->project->id], ['amount' => Money::of(700, 'EGP')]]]);
    Transactions::expense($this->workspace, $private, 2000, $on, $member);
    Transactions::expense($this->workspace, $shared, 5000, [...$on, 'status' => 'draft']);
    Transactions::expense($this->workspace, $shared, 50);
    milestoneOf($this->workspace, $this->project, 4000, isDue: true);
    $other = projectOf($this->workspace, contactOf($this->workspace, 'Mona'), ['currency' => 'USD']);
    milestoneOf($this->workspace, $other, 10, isDue: true);

    $of = fn (int $income, int $expenses, int $open, bool $converted = false) => ['income' => money($income), 'expenses' => money($expenses), 'profit' => money($income - $expenses), 'minutes' => null, 'effective_hourly_rate' => null, 'open' => money($open), 'is_converted' => $converted, 'unconverted_currencies' => []];
    expect(($this->numbers)("{$this->project->id}/profitability"))->toBe($of(14000, 300, 4000))
        ->and(($this->numbers)("{$this->project->id}/profitability", $member))->toBe($of(14000, 2300, 4000))
        ->and(($this->numbers)('profitability'))->toBe($of(14000, 300, 4500, true))
        ->and(($this->numbers)('profitability?filter[contact_id]='.strtoupper($this->contact->id)))->toBe($of(14000, 300, 4000))
        ->and(($this->numbers)('profitability?filter[contact_id]=01j00000000000000000000000'))->toBe($of(0, 0, 0));
    ($this->client)()->getJson('/api/v1/projects/profitability?filter[contact_id]=x')->assertValidationFailed(['filter.contact_id'])->assertContract();
});

it('answers quickly over 50,000 transactions, also right after an import', function () {
    $account = Accounts::make($this->workspace);
    $import = fn () => Tenants::within($this->workspace, function () use ($account) {
        DB::statement(<<<'SQL'
            insert into transactions (id, workspace_id, type, direction, status, account_id, amount, currency, fx_rate, base_amount, occurred_on, visibility, created_by, created_at, updated_at)
            select lower('01J' || lpad(n::text, 23, '0')), ?, case when n % 5 = 0 then 'income' else 'expense' end, case when n % 5 = 0 then 'in' else 'out' end, 'posted', ?, 100, 'EGP', 1, 100, current_date - n / 10, 'workspace', ?, now(), now()
            from generate_series(1, 50000) n
            SQL, [$this->workspace->id, $account->id, $this->workspace->owner_id]);
        DB::statement(<<<'SQL'
            insert into transaction_lines (id, workspace_id, transaction_id, position, project_id, amount, base_amount, created_at, updated_at)
            select t.id, t.workspace_id, t.id, 0, ?, 100, 100, now(), now() from transactions t where t.workspace_id = ?
            SQL, [$this->project->id, $this->workspace->id]);
    });
    // Counted while they have pages and no rows: the worst statistics there are.
    DB::beginTransaction();
    $import();
    DB::rollBack();
    DB::statement('analyze transactions');
    DB::statement('analyze transaction_lines');
    $import();

    RestrictedDatabaseRole::assume();
    $started = microtime(true);
    expect(($this->numbers)("{$this->project->id}/profitability"))->toMatchArray(['income' => money(1000000), 'expenses' => money(4000000)])
        ->and(($this->numbers)('profitability')['profit'])->toBe(money(-3000000));
    ($this->client)()->getJson('/api/v1/projects')->assertOk();
    expect(microtime(true) - $started)->toBeLessThan(5);
});

it('counts a payment for its project, whoever makes it and however', function () {
    $milestone = milestoneOf($this->workspace, $this->project, 4000, isDue: true);
    $account = Accounts::make($this->workspace);
    ($this->client)()->postJson("/api/v1/dues/{$milestone->due_id}/settle", ['account_id' => $account->id, 'amount' => money(1000)])->assertCreated();
    expect(($this->numbers)("{$this->project->id}/profitability"))->toMatchArray(['income' => money(1000), 'open' => money(3000)]);
});

it('puts the project on the line of a transaction that is linked', function () {
    $account = Accounts::make($this->workspace);
    $link = function (array $data = [], $user = null) use ($account) {
        $transaction = Transactions::income($this->workspace, $account, 100, $data);
        $milestone = milestoneOf($this->workspace, $this->project, 100, isDue: true);
        ($this->client)($user)->postJson("/api/v1/dues/{$milestone->due_id}/settle", ['transaction_id' => $transaction->id])->assertCreated()->assertContract();

        return stored($this->workspace, $transaction);
    };
    $linked = $link(['description' => 'Bank']);
    expect($linked->lines->sole()->project_id)->toBe($this->project->id)->and($linked->lines->sole()->amount)->toBe(100)->and($linked->contact_id)->toBe($this->project->contact_id)
        ->and(($this->numbers)("{$this->project->id}/profitability"))->toMatchArray(['income' => money(100)]);

    // What it says already stays.
    $other = projectOf($this->workspace);
    expect($link(['lines' => [['project_id' => $other->id]]])->lines->sole()->project_id)->toBe($other->id)
        ->and($link(['lines' => [['amount' => Money::of(60, 'EGP')], ['amount' => Money::of(40, 'EGP')]]])->lines->pluck('project_id')->all())->toBe([null, null]);
    // Somebody who may pay the due and not change the transaction, and a project that takes nothing: the due is paid all the same.
    $clerk = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Clerk', ['dues.view', 'dues.update', 'dues.manage', 'transactions.view', 'transactions.create', 'accounts.view']));
    expect($link(user: $clerk)->lines->sole()->project_id)->toBeNull();
    $milestone = milestoneOf($this->workspace, $this->project, 100, isDue: true);
    Features::disable($this->workspace, 'projects');
    $transaction = Transactions::income($this->workspace, $account, 100);
    ($this->client)()->postJson("/api/v1/dues/{$milestone->due_id}/settle", ['transaction_id' => $transaction->id])->assertCreated();
    $linked = stored($this->workspace, $transaction);
    expect($linked->lines->sole()->project_id)->toBeNull()->and($linked->contact_id)->toBe($this->project->contact_id);
});

it('takes a payment for a project that is gone', function (bool $isOff) {
    $milestone = milestoneOf($this->workspace, $this->project, 4000, isDue: true);
    // Not by the API, which refuses to delete it.
    $isOff ? Features::disable($this->workspace, 'projects') : Tenants::within($this->workspace, fn () => $this->project->delete());
    $payment = ($this->client)()->postJson("/api/v1/dues/{$milestone->due_id}/settle", ['account_id' => Accounts::make($this->workspace)->id])->assertCreated()->assertContract();
    expect(stored($this->workspace, $payment->json('data.payments.0.transaction_id'))->lines->sole()->project_id)->toBeNull();
})->with(['deleted' => false, 'switched off' => true]);
