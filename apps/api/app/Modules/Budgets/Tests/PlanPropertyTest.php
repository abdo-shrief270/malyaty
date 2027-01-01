<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Budgets\Support\Month;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Testing\Transactions;
use Random\Engine\Mt19937;
use Random\Randomizer;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/SlowPlan.php';

/**
 * Two members go through ten months, change how they plan, what they planned and what they spent, also long ago, and the numbers of every
 * month are what SlowPlan counts for each of them. The seed is in the name of the test.
 */
it('says what a slow recount says, whatever happened before', function (int $seed) {
    $random = new Randomizer(new Mt19937($seed));
    $int = fn (int $from, int $to): int => $random->getInt($from, $to);
    $pick = fn (array $from) => $from[$int(0, count($from) - 1)];
    $now = '2026-03';
    goToMonth($now);
    Rates::feed('2026-02-01', ['EGP' => '48.37']);
    $workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($workspace, 'budgets');
    $users = [$workspace->owner, Tenants::member($workspace, 'admin')];
    $client = fn ($user) => Tenants::as($this, $user, $workspace);
    $opened = ['opening_on' => '2026-01-01'];
    $shared = [Accounts::make($workspace, $opened), Accounts::make($workspace, ['currency' => 'USD', ...$opened])];
    $accounts = array_map(fn ($user) => [...$shared, Accounts::make($workspace, ['visibility' => 'private', ...$opened], as: $user)], $users);
    $categories = [];
    foreach (['Food', 'Home', 'Fun'] as $name) {
        $categories[] = $parent = categoryOf($workspace, $name);
        array_push($categories, categoryOf($workspace, "{$name} 1", parent: $parent), categoryOf($workspace, "{$name} 2", parent: $parent));
    }
    $ids = array_map(fn ($category) => $category->id, $categories);
    $plan = new SlowPlan($workspace, $now);
    $checked = ['category_limit' => 0, 'envelope' => 0, 'percentage' => 0];

    $check = function () use (&$now, $plan, $users, $workspace, &$checked): void {
        $plan->read();
        foreach ($users as $user) {
            foreach (Month::range('2026-02', Month::plus($now, 1)) as $month) {
                $mode = $plan->mode($month);
                $checked[$mode] = ($checked[$mode] ?? 0) + 1;
                $status = budgetStatus($this, $workspace, $user, $month);
                expect([$month, $status['mode'], $status['income']['amount'], $status['expense']['amount']])->toBe([$month, $mode, $plan->income($user, $month), $plan->expense($user, $month)]);

                $numbers = fn (array $rows, Closure $id) => array_combine(array_map($id, $rows), array_map(fn (array $row) => array_slice(usageOf($row), 0, 4), $rows));
                expect($numbers($status['budgets'], fn (array $row) => $row['budget']['scope_id']))->toEqual($plan->limitsIn($user, $month));
                if ($mode === 'category_limit') {
                    $total = $plan->limitTotal($user, $month);
                    expect([$status['total']['amount']['amount'], $status['total']['spent']['amount']])->toBe([$total['amount'], $total['spent']]);
                }
                if ($mode === 'percentage') {
                    $groups = $plan->groupsIn($user, $month);
                    $shares = 0;
                    foreach ($status['percentage']['groups'] as $row) {
                        expect([$row['target_percent'], $row['spent']['amount']])->toBe($groups[$row['group']])
                            ->and(abs($row['amount']['amount'] - $plan->income($user, $month) * $row['target_percent'] / 100))->toBeLessThan(1);
                        $shares += $row['amount']['amount'];
                    }
                    expect($status['percentage']['without_group']['spent']['amount'])->toBe($groups[''][1])->and($shares)->toBe($plan->income($user, $month))
                        ->and($status['total']['left']['amount'])->toBe($plan->income($user, $month) - $plan->expense($user, $month));
                }
                if ($mode === 'envelope') {
                    $answer = envelopesOf($this, $workspace, $user, $month);
                    $slow = $plan->envelopesIn($user, $month);
                    expect($numbers($answer['envelopes'], fn (array $row) => $row['category']['id']))->toEqual($slow['usages'])
                        ->and([$answer['without_envelope']['spent']['amount'], $answer['to_allot']['amount'], $answer['from_before']['amount']])->toBe([$slow['without'], $slow['to_allot'], $slow['from_before']]);
                    // The sentence in EnvelopeStatus.
                    $all = array_sum(array_map(fn (string $each) => $plan->income($user, $each) - $plan->expense($user, $each), $plan->run($month)));
                    expect(array_sum(array_map(fn (array $row) => $row['left']['amount'], $answer['envelopes'])) + $answer['without_envelope']['left']['amount'] + $answer['to_allot']['amount'])->toBe($all);
                }
            }
        }
    };

    $modes = ['category_limit', 'envelope', 'percentage', 'none'];
    $switch = function (string $mode) use (&$now, $plan, $client, $users, $int): void {
        $needs = $int(0, 100);
        $wants = $int(0, 100 - $needs);
        $targets = ['needs' => $needs, 'wants' => $wants, 'savings' => 100 - $needs - $wants];
        $client($users[0])->putJson('/api/v1/workspace/budget-mode', ['mode' => $mode, ...($mode === 'percentage' ? ['targets' => $targets] : [])])->assertOk();
        $plan->modes[$now] = $mode;
        if ($mode === 'percentage') {
            $plan->targets[$now] = $targets;
        }
    };
    $spend = function () use (&$now, $int, $pick, $users, $accounts, $ids, $workspace): void {
        $n = $int(0, 1);
        $account = $pick($accounts[$n]);
        $amount = $int(2, 9999);
        $data = ['occurred_on' => sprintf('%s-%02d', $pick(Month::range('2026-02', $now)), $int(1, 20)), 'status' => $pick(['posted', 'posted', 'posted', 'pending'])];
        if ($int(0, 3) === 0) {
            Transactions::income($workspace, $account, $amount * 3, $data, $users[$n]);

            return;
        }
        $part = $int(1, $amount - 1);
        $lines = $int(0, 2) === 0
            ? [['category_id' => $pick($ids), 'amount' => Money::of($part, $account->currency)], ['category_id' => $pick([...$ids, null]), 'amount' => Money::of($amount - $part, $account->currency)]]
            : [['category_id' => $pick([...$ids, null])]];
        Transactions::expense($workspace, $account, $amount, [...$data, 'lines' => $lines], $users[$n]);
    };
    $change = function () use ($int, $pick, $users, $ids, $workspace, $client): void {
        $rows = Tenants::within($workspace, fn () => Transaction::query()->where('status', 'posted')->with('lines')->orderBy('id')->get()->all());
        if ($rows === []) {
            return;
        }
        $row = $pick($rows);
        $user = array_find($users, fn ($user) => $user->id === $row->owner_user_id) ?? $users[0];
        $url = "/api/v1/transactions/{$row->id}";
        match ($int(0, 3)) {
            0 => $client($user)->postJson("{$url}/void", ['reason' => 'Twice'])->assertOk(),
            1 => $client($user)->patchJson($url, ['occurred_on' => sprintf('2026-%02d-%02d', $int(2, 3), $int(1, 20))])->assertOk(),
            2 => count($row->lines) === 1 ? $client($user)->patchJson($url, ['amount' => money($int(2, 9999), $row->currency)])->assertOk() : null,
            3 => $row->type === 'expense' ? $client($user)->patchJson($url, ['lines' => [['category_id' => $pick($ids)]]])->assertOk() : null,
        };
    };
    $planSomething = function () use (&$now, $plan, $client, $users, $int, $random, $ids, $pick): void {
        if ($plan->mode($now) === 'category_limit') {
            $limits = [];
            foreach ($random->pickArrayKeys($ids, $int(1, 6)) as $key) {
                $limits[$ids[$key]] = ['amount' => $int(1, 20000), 'rollover' => $int(0, 2) > 0];
            }
            $client($users[0])->putJson('/api/v1/budgets/category-limits', ['limits' => array_map(fn (string $id) => ['category_id' => $id, 'amount' => money($limits[$id]['amount']), 'rollover' => $limits[$id]['rollover']], array_keys($limits))])->assertOk();
            foreach ($plan->limits as $n => $limit) {
                if ($limit->last !== null) {
                    continue;
                }
                if (isset($limits[$limit->category])) {
                    $limit->amounts[$now] = $limits[$limit->category]['amount'];
                    $limit->rollover = $limits[$limit->category]['rollover'];
                    unset($limits[$limit->category]);
                } elseif ($limit->first === $now) {
                    unset($plan->limits[$n]);
                } else {
                    $limit->last = Month::plus($now, -1);
                }
            }
            foreach ($limits as $id => $limit) {
                $plan->limits[] = (object) ['category' => $id, 'first' => $now, 'last' => null, 'amounts' => [$now => $limit['amount']], 'rollover' => $limit['rollover']];
            }
        } elseif ($plan->mode($now) === 'envelope') {
            // Any month of this time, or one to come.
            $month = $pick([...$plan->run($now), Month::plus($now, 1)]);
            $rows = [];
            foreach ($random->pickArrayKeys($ids, $int(1, 5)) as $key) {
                $rows[$ids[$key]] = $int(0, 5) === 0 ? null : [$int(0, 9000), $int(0, 1) === 1];
            }
            $client($users[1])->putJson("/api/v1/envelopes?month={$month}", ['envelopes' => array_map(fn (string $id) => ['category_id' => $id, ...($rows[$id] === null ? ['amount' => null] : ['amount' => money($rows[$id][0]), 'rollover' => $rows[$id][1]])], array_keys($rows))])->assertOk();
            $plan->envelopes[$month] = array_filter([...$plan->envelopes[$month] ?? [], ...$rows]);
        } elseif ($plan->mode($now) === 'percentage') {
            $client($users[0])->patchJson('/api/v1/categories/'.$pick($ids), ['budget_group' => $pick(['needs', 'wants', 'savings', null])])->assertOk();
        }
    };

    $switch($modes[$seed % 3]);
    for ($month = 1; $month <= 9; $month++) {
        for ($i = 0; $i < 12; $i++) {
            match ($int(0, 7)) {
                0, 1, 2, 3 => $spend(),
                4 => $change(),
                5, 6 => $planSomething(),
                7 => $int(0, 3) === 0 ? $switch($pick($modes)) : null,
            };
        }
        if ($month % 3 === 0) {
            $check();
        }
        $now = Month::plus($now, 1);
        goToMonth($now);
    }
    $check();
    expect($checked[$modes[$seed % 3]])->toBeGreaterThan(0);
    Transactions::assertBalanced($workspace);
})->with(range(1, 8));
