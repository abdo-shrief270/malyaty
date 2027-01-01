<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/Helpers.php';

/**
 * As the role the application has in production, so with the row-level security in every plan, and first right after an
 * import, when PostgreSQL still takes the tables for empty.
 */
it('answers quickly over 50,000 transactions, also right after an import', function () {
    Storage::fake('local');
    $workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    $member = Tenants::member($workspace);
    $accounts = [Accounts::make($workspace), Accounts::make($workspace), Accounts::make($workspace, ['visibility' => 'private'], as: $member), Accounts::make($workspace, ['currency' => 'USD'])];
    $food = categoryOf($workspace);
    $category = categoryOf($workspace, 'Restaurants', parent: $food);
    // One of the categories the lines are spread over, so some of them do not count.
    handedOver($workspace);
    [$tag, $contact] = [tagOf($workspace, 'trip'), contactOf($workspace)];
    // Ten a day for thirteen years: a third of them private, one in five a side of a transfer, one in ten in two lines.
    $import = fn () => Tenants::within($workspace, function () use ($workspace, $member, $accounts, $category, $tag, $contact) {
        DB::statement(<<<'SQL'
            insert into transactions (id, workspace_id, type, direction, status, account_id, amount, currency, fx_rate, base_amount, occurred_on, contact_id, transfer_group_id, visibility, owner_user_id, created_by, voided_at, void_reason, created_at, updated_at)
            select lower('01J' || lpad(n::text, 23, '0')), ?, case when n % 10 > 7 then 'transfer' when n % 10 = 0 then 'income' else 'expense' end, case when n % 10 in (0, 9) then 'in' else 'out' end, case n % 50 when 1 then 'draft' when 2 then 'pending' else 'posted' end,
                (array[?, ?, ?, ?])[1 + n % 4], 100 + n % 9000, case n % 4 when 3 then 'USD' else 'EGP' end, 1, 100 + n % 9000, current_date - n / 10, case n % 100 when 0 then ? end,
                case when n % 10 > 7 then lower('01K' || lpad((n / 10)::text, 23, '0')) end, case n % 4 when 2 then 'private' else 'workspace' end, case n % 4 when 2 then ? end, ?, null, null, now(), now()
            from generate_series(1, 50000) n
            SQL, [$workspace->id, ...array_map(fn ($account) => $account->id, $accounts), $contact->id, $member->id, $workspace->owner_id]);
        DB::statement(<<<'SQL'
            insert into transaction_lines (id, workspace_id, transaction_id, position, category_id, amount, base_amount, created_at, updated_at)
            select lower(p || right(t.id, 25)), t.workspace_id, t.id, p, case when t.type = 'transfer' or right(t.id, 2) in ('17', '10') then null when right(t.id, 1) = '3' then ?
                else (select id from categories c where c.workspace_id = t.workspace_id and c.kind = t.type and c.id <> ? order by md5(c.id || right(t.id, 2)) limit 1) end, t.amount / n + p * (t.amount % n), t.base_amount / n + p * (t.base_amount % n), now(), now()
            from transactions t cross join lateral (select case when right(t.id, 1) = '4' then 2 else 1 end as n) parts cross join lateral generate_series(0, n - 1) p where t.workspace_id = ?
            SQL, [$category->id, $category->id, $workspace->id]);
        DB::statement(<<<'SQL'
            insert into taggables (id, workspace_id, tag_id, taggable_type, taggable_id, created_at)
            select t.id, t.workspace_id, ?, 'transaction', t.id, now() from transactions t where t.workspace_id = ? and right(t.id, 2) = '13'
            SQL, [$tag->id, $workspace->id]);
    });

    // Counted while they have pages and no rows: the worst statistics there are, with which one report took ten minutes.
    DB::beginTransaction();
    $import();
    DB::rollBack();
    foreach (['transactions', 'transaction_lines', 'taggables'] as $table) {
        DB::statement("analyze {$table}");
    }
    $import();

    // A rate for every day: thousands of the transfers are worth what the other side says, and the owner does not see it.
    app(WorkspaceContext::class)->withoutTenancy(fn () => DB::statement(<<<'SQL'
        insert into exchange_rates (id, rate_on, base, quote, rate, source, created_at, updated_at)
        select lower('01J' || lpad(n::text, 23, '0')), current_date - n, 'USD', 'EGP', 50 + n % 7, 'test', now(), now() from generate_series(0, 5100) n
        SQL));

    $times = [];
    $time = function (string $name, string $url, array $query = [], bool $isPost = false) use ($workspace, &$times) {
        $client = Tenants::as($this, $workspace->owner, $workspace);
        $started = microtime(true);
        $answer = $isPost ? $client->postJson("/api/v1/{$url}", $query)->assertSuccessful() : $client->getJson("/api/v1/{$url}?".http_build_query($query))->assertOk();
        $times[$name] = (int) round((microtime(true) - $started) * 1000);

        return $answer;
    };
    [$years, $month] = [['from' => now()->subYears(5)->addDays(3)->toDateString(), 'to' => now()->toDateString()], ['from' => now()->subYear()->startOfMonth()->toDateString(), 'to' => now()->subYear()->endOfMonth()->toDateString()]];
    $all = function (string $when) use ($time, $years, $month, $accounts, $contact, $tag, $food) {
        $answers = [];
        foreach (['five years' => $years, 'a month' => $month] as $span => $period) {
            foreach (['by-category', 'trend'] as $report) {
                foreach ([[], ['account_id' => $accounts[0]->id], ['contact_id' => $contact->id], ['tag_id' => $tag->id], ['category_id' => $food->id]] as $filter) {
                    $answers[] = $time("{$when}: {$report}, {$span}, ".array_key_first([...$filter, 'all' => 1]), "reports/{$report}", [...$period, 'filter' => $filter, ...($report === 'trend' ? ['interval' => 'week'] : [])])->json('data');
                }
            }
            foreach (['category', 'month', 'contact', 'account', 'tag'] as $by) {
                $answers[] = $time("{$when}: custom, {$span}, {$by}", 'reports/custom', [...$period, 'show' => 'flow', 'by' => $by], isPost: true)->json('data');
            }
            // Made at once in a test, so this is the time of the file as well.
            $time("{$when}: file, {$span}", 'reports/export', [...$period, 'report' => 'custom', 'format' => 'xlsx', 'show' => 'spending', 'by' => 'tag'], isPost: true);
            $answers[] = $time("{$when}: cash-flow, {$span}", 'reports/cash-flow', $period)->json('data');
            $answers[] = $time("{$when}: cash-flow, {$span}, account_id", 'reports/cash-flow', [...$period, 'filter' => ['account_id' => $accounts[3]->id], 'interval' => 'week'])->json('data');
        }
        $time("{$when}: dashboard", 'dashboard');

        return $answers;
    };

    RestrictedDatabaseRole::assume();
    $time('warm', 'reports/trend');
    $before = $all('after an import');
    DB::statement('reset role');
    foreach (['transactions', 'transaction_lines', 'taggables'] as $table) {
        DB::statement("analyze {$table}");
    }
    RestrictedDatabaseRole::assume();
    expect($all('with statistics'))->toBe($before);
    // Each takes less than 0.3 s on a small machine. The bound leaves room for a busy one; a wrong plan takes ten seconds.
    expect(array_filter($times, fn (int $milliseconds) => $milliseconds > 3000))->toBe([]);
});
