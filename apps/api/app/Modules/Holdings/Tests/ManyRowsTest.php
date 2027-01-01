<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Holdings\Testing\Metals;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Helpers.php';

// It is worked out each time, so it has to be quick: as the role the application has in production, and with old statistics, right after an import.
it('answers quickly over 50,000 transactions, 300 holdings and 2,000 dues', function () {
    $workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    Features::enable($workspace, 'holdings');
    foreach (range(0, 60) as $back) {
        Rates::feed(now()->subMonths($back)->toDateString(), ['EGP' => '5'.$back % 9]);
        Metals::feed(now()->subMonths($back)->toDateString(), '2650.4');
    }
    $accounts = array_map(fn (string $currency) => Accounts::make($workspace, ['currency' => $currency, 'opening_on' => '2010-01-01']), ['EGP', 'EGP', 'USD', 'EGP']);
    $gold = holdingOf($workspace, ['type' => 'gold']);
    $car = holdingOf($workspace);
    $contact = contactOf($workspace);
    $import = fn () => Tenants::within($workspace, function () use ($workspace, $accounts, $gold, $car, $contact) {
        DB::statement(<<<'SQL'
            insert into transactions (id, workspace_id, type, direction, status, account_id, amount, currency, fx_rate, base_amount, occurred_on, visibility, created_by, created_at, updated_at)
            select lower('01J' || lpad(n::text, 23, '0')), ?, case when n % 3 = 0 then 'income' else 'expense' end, case when n % 3 = 0 then 'in' else 'out' end, 'posted', (array[?, ?, ?, ?])[1 + n % 4], 100 + n % 9000, case n % 4 when 2 then 'USD' else 'EGP' end, 1, 100 + n % 9000,
                current_date - n / 27, 'workspace', ?, now(), now() from generate_series(1, 50000) n
            SQL, [$workspace->id, ...array_map(fn ($account) => $account->id, $accounts), $workspace->owner_id]);
        foreach ([$gold, $car] as $number => $holding) {
            $row = (array) DB::table('holdings')->find($holding->id);
            DB::table('holdings')->insert(array_map(fn (int $n) => [...$row, 'id' => sprintf('01jb%022d', $n * 2 + $number)], range(1, 149)));
        }
        DB::statement("insert into holding_valuations (id, workspace_id, holding_id, valued_on, amount, created_at, updated_at) select lower('01K' || lpad(row_number() over ()::text, 23, '0')), h.workspace_id, h.id, current_date - 30 * n - 1, 1000 * n, now(), now() from holdings h cross join generate_series(1, 60) n where h.type = 'vehicle'");
        DB::statement(<<<'SQL'
            insert into dues (id, workspace_id, contact_id, direction, kind, title, amount, settled_amount, currency, status, created_at, updated_at)
            select lower('01J' || lpad(n::text, 23, '0')), ?, ?, 'payable', 'other', 'Due', 1000, 500, 'EGP', 'partial', now() - interval '1 day' * n, now() from generate_series(1, 2000) n
            SQL, [$workspace->id, $contact->id]);
        DB::statement("insert into due_payments (id, workspace_id, due_id, transaction_id, amount, currency, created_at, updated_at) select d.id, d.workspace_id, d.id, d.id, 500, 'EGP', now(), now() from dues d");
    });
    // Statistics that say there is nothing, as they are right after an import: the worst that can happen to the plans.
    DB::beginTransaction();
    $import();
    DB::rollBack();
    foreach (['transactions', 'dues', 'due_payments', 'holdings', 'holding_valuations'] as $table) {
        DB::statement("analyze {$table}");
    }
    $import();
    RestrictedDatabaseRole::assume();
    $times = [];
    foreach (['warm' => 'holdings', 'today' => 'net-worth', 'five years' => 'net-worth/history?months=60', 'widget' => 'dashboard?keys=net_worth', 'list' => 'holdings?limit=100'] as $name => $path) {
        $started = microtime(true);
        Tenants::as($this, $workspace->owner, $workspace)->getJson("/api/v1/{$path}")->assertOk();
        $times[$name] = (int) round((microtime(true) - $started) * 1000);
    }
    expect(array_filter($times, fn (int $milliseconds) => $milliseconds > 3000))->toBe([]);
});
