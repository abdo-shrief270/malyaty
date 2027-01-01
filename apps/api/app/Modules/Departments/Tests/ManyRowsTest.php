<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/../../Branches/Tests/Helpers.php';

/** As in ManyRowsTest of Reports: the role of production, and first right after an import, when PostgreSQL still takes the tables for empty. */
it('adds up 50,000 transactions of branches and departments quickly, also right after an import', function () {
    $workspace = Tenants::workspace(attributes: ['type' => 'business', 'base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($workspace, 'branches', 'departments');
    $member = Tenants::member($workspace);
    $accounts = [Accounts::make($workspace), Accounts::make($workspace, ['visibility' => 'private'], as: $member)];
    $ids = fn (array $units) => '{'.implode(',', array_column($units, 'id')).'}';
    $branches = array_map(fn (int $n) => companyBranch($workspace, "B{$n}"), range(1, 10));
    $departments = array_map(fn (int $n) => companyDepartment($workspace, "D{$n}"), range(1, 20));
    Tenants::within($workspace, function () use ($workspace, $member, $accounts, $branches, $departments, $ids) {
        DB::statement(<<<'SQL'
            insert into transactions (id, workspace_id, type, direction, status, account_id, amount, currency, fx_rate, base_amount, occurred_on, visibility, owner_user_id, branch_id, created_by, created_at, updated_at)
            select lower('01J' || lpad(n::text, 23, '0')), ?, 'expense', 'out', case when n % 50 = 2 then 'pending' else 'posted' end, case when n % 4 = 2 then ? else ? end, 100 + n % 9000, 'EGP', 1, 100 + n % 9000,
                ?::date - n / 28, case n % 4 when 2 then 'private' else 'workspace' end, case n % 4 when 2 then ? end, (?::text[])[1 + n % 11], ?, now(), now()
            from generate_series(1, 50000) n
            SQL, [$workspace->id, $accounts[1]->id, $accounts[0]->id, now('Africa/Cairo')->toDateString(), $member->id, $ids($branches), $workspace->owner_id]);
        DB::statement(<<<'SQL'
            insert into transaction_lines (id, workspace_id, transaction_id, position, department_id, amount, base_amount, created_at, updated_at)
            select t.id, t.workspace_id, t.id, 0, (?::text[])[1 + right(t.id, 5)::int % 21], t.amount, t.base_amount, now(), now() from transactions t where t.workspace_id = ?
            SQL, [$ids($departments), $workspace->id]);
    });

    $times = [];
    $get = function (string $when, string $url) use ($workspace, $member, &$times): array {
        $started = microtime(true);
        $answer = Tenants::as($this, $member, $workspace)->getJson("/api/v1/{$url}")->assertOk()->json();
        $times["{$when}: {$url}"] = (int) round((microtime(true) - $started) * 1000);

        return $answer;
    };
    $period = 'from='.now()->subYears(5)->addDays(3)->toDateString().'&to='.now('Africa/Cairo')->toDateString();
    $all = fn (string $when) => array_map(fn (string $url) => $get($when, $url), ["branches/summary?{$period}", "departments/summary?{$period}", "transactions?filter[branch_id]={$branches[0]->id}"]);
    RestrictedDatabaseRole::assume();
    $get('first', 'me/capabilities');
    $before = $all('after an import');
    DB::statement('reset role');
    DB::statement('analyze transactions, transaction_lines');
    RestrictedDatabaseRole::assume();
    expect($all('with statistics'))->toBe($before);
    $sum = fn (array $amounts) => array_sum(array_column($amounts, 'amount'));
    $flows = array_column($before[0]['data']['branches'], 'flow');
    expect($sum([...array_column($flows, 'out'), $before[0]['data']['without']['out']]))->toBe($before[1]['data']['total']['amount'])
        ->and($sum([...array_column($before[1]['data']['departments'], 'own_amount'), $before[1]['data']['without']]))->toBe($before[1]['data']['total']['amount']);
    // Each takes less than half a second on a small machine. The bound leaves room for a busy one; a wrong plan takes ten seconds.
    expect(array_filter($times, fn (int $milliseconds) => $milliseconds > 3000))->toBe([]);
});
