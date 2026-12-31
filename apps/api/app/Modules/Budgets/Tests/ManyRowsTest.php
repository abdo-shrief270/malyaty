<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Budgets\Actions\RaiseBudgetAlerts;
use App\Modules\Budgets\Support\Month;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/../../Projects/Tests/Helpers.php';

/** As in ManyRowsTest of Reports: the role of production, and first right after an import, when PostgreSQL still takes the tables for empty. */
it('answers quickly over 50,000 transactions, also right after an import', function () {
    $months = array_map(fn (int $ago) => Month::plus(now('Africa/Cairo')->format('Y-m'), -$ago), range(60, 0));
    // Everything was planned five years ago, so all of it is carried over since.
    $this->travelTo("{$months[0]}-15 10:00:00");
    $workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($workspace, 'budgets', 'projects');
    $member = Tenants::member($workspace);
    $accounts = [Accounts::make($workspace), Accounts::make($workspace, ['visibility' => 'private'], as: $member)];
    $project = projectOf($workspace);
    $food = categoryOf($workspace);
    $categories = [$food, ...array_map(fn (int $n) => categoryOf($workspace, "C{$n}", parent: $n < 10 ? $food : null), range(1, 29))];
    $client = fn () => Tenants::as($this, $workspace->owner, $workspace);
    $client()->postJson('/api/v1/budgets', ['scope_type' => 'project', 'scope_id' => $project->id, 'amount' => money(50000), 'rollover' => true])->assertCreated();
    planBy($workspace, 'envelope');
    foreach ([$months[0], $months[1]] as $month) {
        $client()->putJson("/api/v1/envelopes?month={$month}", ['envelopes' => array_map(fn ($category) => ['category_id' => $category->id, 'amount' => money(50000), 'rollover' => true], $categories)])->assertOk();
    }

    $import = fn () => Tenants::within($workspace, function () use ($workspace, $member, $accounts, $categories, $project) {
        DB::statement(<<<'SQL'
            insert into transactions (id, workspace_id, type, direction, status, account_id, amount, currency, fx_rate, base_amount, occurred_on, visibility, owner_user_id, created_by, created_at, updated_at)
            select lower('01J' || lpad(n::text, 23, '0')), ?, case when n % 10 = 0 then 'income' else 'expense' end, case when n % 10 = 0 then 'in' else 'out' end, case n % 50 when 1 then 'draft' when 2 then 'pending' else 'posted' end,
                case when n % 4 = 2 then ? else ? end, 100 + n % 9000, 'EGP', 1, 100 + n % 9000, ?::date - n / 28, case n % 4 when 2 then 'private' else 'workspace' end, case n % 4 when 2 then ? end, ?, now(), now()
            from generate_series(1, 50000) n
            SQL, [$workspace->id, $accounts[1]->id, $accounts[0]->id, now()->toDateString(), $member->id, $workspace->owner_id]);
        DB::statement(<<<'SQL'
            insert into transaction_lines (id, workspace_id, transaction_id, position, category_id, project_id, amount, base_amount, created_at, updated_at)
            select t.id, t.workspace_id, t.id, 0, case when t.type = 'expense' then (?::text[])[1 + right(t.id, 5)::int % 30] end, case when right(t.id, 1) = '3' then ? end, t.amount, t.base_amount, now(), now()
            from transactions t where t.workspace_id = ?
            SQL, ['{'.implode(',', array_map(fn ($category) => $category->id, $categories)).'}', $project->id, $workspace->id]);
    });
    $this->travelTo(now()->addMonths(60));
    // Counted while they have pages and no rows, the worst statistics there are.
    DB::beginTransaction();
    $import();
    DB::rollBack();
    foreach (['transactions', 'transaction_lines'] as $table) {
        DB::statement("analyze {$table}");
    }
    $import();

    $times = [];
    $time = function (string $name, Closure $do) use (&$times) {
        $started = microtime(true);
        $answer = $do();
        $times[$name] = (int) round((microtime(true) - $started) * 1000);

        return $answer;
    };
    $get = fn (string $url) => Tenants::as($this, $member, $workspace)->getJson("/api/v1/{$url}")->assertOk()->json();
    $all = fn (string $when) => array_map(fn (string $url) => $time("{$when}: {$url}", fn () => $get($url)), ['budgets/status', 'envelopes', 'dashboard?keys=budgets']);
    RestrictedDatabaseRole::assume();
    $get('me/capabilities');
    $before = $all('after an import');
    $time('alerts', fn () => Tenants::within($workspace, fn () => app(RaiseBudgetAlerts::class)->handle(now()->format('Y-m'), $food->id, $project->id)));
    DB::statement('reset role');
    foreach (['transactions', 'transaction_lines'] as $table) {
        DB::statement("analyze {$table}");
    }
    RestrictedDatabaseRole::assume();
    expect($all('with statistics'))->toBe($before)->and($before[1]['data']['envelopes'])->toHaveCount(30);
    // Each takes less than a second on a small machine. The bound leaves room for a busy one; a wrong plan takes ten seconds.
    expect(array_filter($times, fn (int $milliseconds) => $milliseconds > 3000))->toBe([]);
});
