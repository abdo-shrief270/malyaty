<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Actions\CheckBalances;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/../../Projects/Tests/Helpers.php';
require_once __DIR__.'/../../CostCenters/Tests/Helpers.php';

it('lists quickly among 50,000 rows', function () {
    $workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    $member = Tenants::member($workspace);
    $accounts = [Accounts::make($workspace), Accounts::make($workspace), Accounts::make($workspace, ['visibility' => 'private'], as: $member)];
    $food = categoryOf($workspace);
    $category = categoryOf($workspace, 'Restaurants', parent: $food);
    $tag = tagOf($workspace, 'trip');
    $contact = contactOf($workspace);
    // Ten a day for thirteen years, some of them private, planned, tagged or without a category.
    Tenants::within($workspace, function () use ($workspace, $member, $accounts, $category, $tag, $contact) {
        DB::statement(<<<'SQL'
            insert into transactions (id, workspace_id, type, direction, status, account_id, amount, currency, fx_rate, base_amount, occurred_on, description, contact_id, visibility, owner_user_id, created_by, search_key, fingerprint, created_at, updated_at)
            select lower('01J' || lpad(n::text, 23, '0')), ?, case n % 5 when 0 then 'income' else 'expense' end, case n % 5 when 0 then 'in' else 'out' end, case n % 50 when 1 then 'draft' else 'posted' end,
                (array[?, ?, ?])[1 + n % 3], 100 + n % 9000, 'EGP', 1, 100 + n % 9000, current_date - n / 10, 'Entry ' || n, case n % 100 when 0 then ? end,
                case n % 3 when 2 then 'private' else 'workspace' end, case n % 3 when 2 then ? end, ?, 'entry ' || n, repeat('0', 64), now(), now()
            from generate_series(1, 50000) n
            SQL, [$workspace->id, ...array_map(fn ($account) => $account->id, $accounts), $contact->id, $member->id, $workspace->owner_id]);
        DB::statement(<<<'SQL'
            insert into transaction_lines (id, workspace_id, transaction_id, category_id, amount, base_amount, created_at, updated_at)
            select t.id, t.workspace_id, t.id, case right(t.id, 1) when '7' then null when '3' then ? else (select id from categories where workspace_id = t.workspace_id and kind = 'expense' and id <> ? limit 1) end, t.amount, t.base_amount, now(), now()
            from transactions t where t.workspace_id = ?
            SQL, [$category->id, $category->id, $workspace->id]);
        DB::statement(<<<'SQL'
            insert into taggables (id, workspace_id, tag_id, taggable_type, taggable_id, created_at)
            select t.id, t.workspace_id, ?, 'transaction', t.id, now() from transactions t where t.workspace_id = ? and right(t.id, 2) = '10'
            SQL, [$tag->id, $workspace->id]);
        foreach (['transactions', 'transaction_lines', 'taggables'] as $table) {
            DB::statement("analyze {$table}");
        }
    });

    $client = Tenants::as($this, $workspace->owner, $workspace);
    $times = [];
    $time = function (string $name, array $query) use ($client, &$times) {
        $started = microtime(true);
        $response = $client->getJson('/api/v1/transactions?'.http_build_query($query))->assertOk();
        $times[$name] = (int) round((microtime(true) - $started) * 1000);

        return $response;
    };
    $time('warm', []);
    $page = $time('first page', [])->assertContract();
    expect($page->json('data'))->toHaveCount(25);
    $time('next page', ['cursor' => $page->json('meta.next_cursor')]);
    $time('old day', ['filter' => ['occurred_on' => ['to' => now()->subYears(12)->toDateString()]]]);
    $time('month', ['filter' => ['occurred_on' => ['from' => now()->subYears(2)->toDateString(), 'to' => now()->subYears(2)->addMonth()->toDateString()]]]);
    $time('account', ['filter' => ['account_id' => $accounts[0]->id]]);
    $time('category', ['filter' => ['category_id' => $food->id]]);
    $time('without category', ['filter' => ['uncategorised' => 'true']]);
    $time('tag', ['filter' => ['tag_id' => $tag->id]]);
    $time('contact', ['filter' => ['contact_id' => $contact->id]]);
    $time('amount', ['filter' => ['amount' => ['currency' => 'EGP', 'from' => 200, 'to' => 250]]]);
    $time('search', ['filter' => ['search' => 'entry 4321']]);
    $time('search nothing', ['filter' => ['search' => 'nowhere']]);
    $time('drafts', ['filter' => ['status' => 'draft']]);
    $started = microtime(true);
    Tenants::within($workspace, fn () => app(CheckBalances::class)->handle());
    $times['check'] = (int) round((microtime(true) - $started) * 1000);
    // Each takes less than 0.1 s on a small machine. The bound leaves room for a busy one.
    expect(array_filter($times, fn (int $milliseconds) => $milliseconds > 1500))->toBe([]);

    // The pages read an index in its order and sort nothing.
    foreach ([null, $accounts[0]->id] as $accountId) {
        $plan = Tenants::within($workspace, fn () => Transaction::query()->visibleTo($workspace->owner)->when($accountId !== null, fn ($query) => $query->where('account_id', $accountId))
            ->where('status', '<>', 'void')->orderByDesc('occurred_on')->orderByDesc('id')->limit(26)->explain()->implode('QUERY PLAN', "\n"));
        expect($plan)->toContain('Index Scan Backward')->not->toContain('Sort')->not->toContain('Seq Scan');
    }
});

/** As the ManyRowsTest of Reports: the role of production, and first right after an import, when PostgreSQL still takes the tables for empty. */
it('lists quickly by what is in the lines, also right after an import', function () {
    $workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    $member = Tenants::member($workspace);
    $accounts = [Accounts::make($workspace), Accounts::make($workspace, ['visibility' => 'private'], as: $member)];
    $food = categoryOf($workspace);
    $category = categoryOf($workspace, 'Restaurants', parent: $food);
    $tag = tagOf($workspace, 'trip');
    [$project, $car] = [projectOf($workspace)->id, carOf($workspace)->id];
    // Each of the three is in every second line, one in four is private.
    $import = fn () => Tenants::within($workspace, function () use ($workspace, $member, $accounts, $category, $tag, $project, $car) {
        DB::statement(<<<'SQL'
            insert into transactions (id, workspace_id, type, direction, status, account_id, amount, currency, fx_rate, base_amount, occurred_on, visibility, owner_user_id, created_by, created_at, updated_at)
            select lower('01J' || lpad(n::text, 23, '0')), ?, 'expense', 'out', 'posted', case when n % 4 = 2 then ? else ? end, 100 + n % 9000, 'EGP', 1, 100 + n % 9000,
                current_date - n / 28, case n % 4 when 2 then 'private' else 'workspace' end, case n % 4 when 2 then ? end, ?, now(), now()
            from generate_series(1, 50000) n
            SQL, [$workspace->id, $accounts[1]->id, $accounts[0]->id, $member->id, $workspace->owner_id]);
        DB::statement(<<<'SQL'
            insert into transaction_lines (id, workspace_id, transaction_id, position, category_id, project_id, cost_center_id, amount, base_amount, created_at, updated_at)
            select t.id, t.workspace_id, t.id, 0, case when right(t.id, 5)::int % 2 = 0 then ? end, case when right(t.id, 5)::int % 2 = 0 then ? end, case when right(t.id, 5)::int % 2 = 0 then ? end, t.amount, t.base_amount, now(), now()
            from transactions t where t.workspace_id = ?
            SQL, [$category->id, $project, $car, $workspace->id]);
        DB::statement(<<<'SQL'
            insert into taggables (id, workspace_id, tag_id, taggable_type, taggable_id, created_at)
            select t.id, t.workspace_id, ?, 'transaction', t.id, now() from transactions t where t.workspace_id = ? and right(t.id, 5)::int % 2 = 0
            SQL, [$tag->id, $workspace->id]);
    });
    DB::beginTransaction();
    $import();
    DB::rollBack();
    $tables = ['transactions', 'transaction_lines', 'taggables'];
    foreach ($tables as $table) {
        DB::statement("analyze {$table}");
    }
    $import();

    $times = [];
    $all = function (string $when) use ($workspace, $food, $project, $car, $tag, &$times): array {
        $answers = [];
        foreach ([[], ['category_id' => $food->id], ['project_id' => $project], ['cost_center_id' => $car], ['tag_id' => $tag->id], ['uncategorised' => 'true']] as $filter) {
            $started = microtime(true);
            $answers[] = $answer = Tenants::as($this, $workspace->owner, $workspace)->getJson('/api/v1/transactions?'.http_build_query(['filter' => $filter]))->assertOk()->json();
            $times[$when.': '.(array_key_first($filter) ?? 'all')] = (int) round((microtime(true) - $started) * 1000);
            expect($answer['data'])->toHaveCount(25);
        }

        return $answers;
    };
    RestrictedDatabaseRole::assume();
    Tenants::as($this, $workspace->owner, $workspace)->getJson('/api/v1/me/capabilities')->assertOk();
    $before = $all('after an import');
    DB::statement('reset role');
    foreach ($tables as $table) {
        DB::statement("analyze {$table}");
    }
    RestrictedDatabaseRole::assume();
    expect($all('with statistics'))->toBe($before);
    // Each takes less than half a second on a small machine. The bound leaves room for a busy one; a wrong plan takes minutes.
    expect(array_filter($times, fn (int $milliseconds) => $milliseconds > 3000))->toBe([]);
});
