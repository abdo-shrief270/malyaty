<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Helpers.php';

// As the role the application has in production, right after an import, when PostgreSQL still takes the tables for empty.
it('answers quickly over 50,000 transactions', function () {
    $workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    Features::enable($workspace, 'forecast', 'planning', 'calendar');
    $accounts = [Accounts::make($workspace), Accounts::make($workspace), Accounts::make($workspace, ['include_in_safe_to_spend' => false])];
    $category = categoryOf($workspace);
    monthly($workspace, $accounts[0], 'Rent', 100, now()->addDay()->toDateString());
    // Fifty a day, one in five a side of a transfer, one in a thousand still to come.
    Tenants::within($workspace, function () use ($workspace, $accounts, $category) {
        DB::statement(<<<'SQL'
            insert into transactions (id, workspace_id, type, direction, status, account_id, amount, currency, fx_rate, base_amount, occurred_on, transfer_group_id, visibility, created_by, created_at, updated_at)
            select lower('01J' || lpad(n::text, 23, '0')), ?, case when n % 10 > 7 then 'transfer' else 'expense' end, case when n % 10 = 9 then 'in' else 'out' end, case n % 1000 when 1 then 'pending' else 'posted' end,
                (array[?, ?, ?])[1 + n % 3], 100 + n % 9000, 'EGP', 1, 100 + n % 9000, current_date - n / 50 + case n % 1000 when 1 then 1000 else 0 end,
                case when n % 10 > 7 then lower('01K' || lpad((n / 10)::text, 23, '0')) end, 'workspace', ?, now(), now()
            from generate_series(1, 50000) n
            SQL, [$workspace->id, ...array_map(fn ($account) => $account->id, $accounts), $workspace->owner_id]);
        DB::statement("insert into transaction_lines (id, workspace_id, transaction_id, position, category_id, amount, base_amount, created_at, updated_at) select id, workspace_id, id, 0, case type when 'expense' then ? end, amount, base_amount, now(), now() from transactions where workspace_id = ?", [$category->id, $workspace->id]);
    });
    $path = feedOf($this, $workspace);
    $read = function () use ($workspace, $path): array {
        $times = [];
        $month = 'from='.now()->subDays(40)->toDateString().'&to='.now()->addDays(21)->toDateString();
        foreach (['safe-to-spend', 'forecast?months=12&variable=1', 'calendar?'.$month] as $url) {
            $started = microtime(true);
            $answer = Tenants::as($this, $workspace->owner, $workspace)->getJson('/api/v1/'.$url)->assertOk();
            $times[$url] = (int) round((microtime(true) - $started) * 1000);
        }
        expect($answer->json('data.days.2.entries'))->toHaveCount(5)->and($answer->json('data.days.2.more'))->toBeGreaterThan(30);
        $started = microtime(true);
        $this->get($path)->assertOk();
        $times['feed'] = (int) round((microtime(true) - $started) * 1000);

        return $times;
    };
    RestrictedDatabaseRole::assume();
    $times = $read();
    expect(max($times))->toBeLessThan(1000);
});
