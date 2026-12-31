<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;
use Random\Engine\Mt19937;
use Random\Randomizer;

require_once __DIR__.'/Helpers.php';

/**
 * Whatever two members do over the API, in any order, wrong or right: every balance is what is posted, the lines add up,
 * both sides of a transfer agree, and every row is as visible as its account. The seed is in the name of the test, so a
 * failure can be run again.
 */
it('keeps every balance equal to what is recorded', function (int $seed) {
    $random = new Randomizer(new Mt19937($seed));
    $pick = fn (array $from) => $from === [] ? null : $from[$random->getInt(0, count($from) - 1)];
    Carbon::setTestNow('2026-03-15 10:00:00');
    Rates::feed('2026-03-01', ['EGP' => '50']);
    $workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    $users = [$workspace->owner, Tenants::member($workspace)];
    $accounts = [
        Accounts::make($workspace, ['name' => 'A'], 100000), Accounts::make($workspace, ['name' => 'B'], as: $users[1]), Accounts::make($workspace, ['name' => 'C', 'currency' => 'USD'], 5000),
        Accounts::make($workspace, ['name' => 'D', 'currency' => 'USD', 'visibility' => 'private'], as: $users[1]), Accounts::make($workspace, ['name' => 'E', 'visibility' => 'private']),
    ];
    $tag = tagOf($workspace, 't');
    $answers = [];

    for ($step = 0; $step < 70; $step++) {
        $client = Tenants::as($this, $user = $pick($users), $workspace);
        $ids = Tenants::within($workspace, fn () => Transaction::query()->visibleTo($user)->orderBy('id')->pluck('id')->all());
        [$account, $other, $id] = [$pick($accounts), $pick($accounts), $pick($ids) ?? '01jabcdefghjkmnpqrstvwxyz0'];
        $amount = $random->getInt(2, 9999);
        $day = $pick(['2026-03-01', '2026-03-10', '2026-03-15', '2026-03-20']);
        $status = $pick(['posted', 'posted', 'draft', 'pending']);
        $lines = $pick([[[]], [['amount' => money(1, $account->currency)], ['amount' => money($amount - 1, $account->currency)]]]);
        $url = '/api/v1/transactions';

        $response = match ($random->getInt(0, 12)) {
            0, 1, 2 => $client->postJson($url, ['type' => $pick(['income', 'expense']), 'account_id' => $account->id, 'amount' => money($amount, $account->currency), 'lines' => $lines, 'occurred_on' => $day, 'status' => $status]),
            3, 4 => $client->postJson("{$url}/transfer", ['from_account_id' => $account->id, 'to_account_id' => $other->id, 'amount' => money($amount, $account->currency), 'status' => $status, ...($account->currency === $other->currency ? [] : ['received' => money($random->getInt(1, 9999), $other->currency)])]),
            5 => $client->patchJson("{$url}/{$id}", ['amount' => money($amount, $account->currency)]),
            6 => $client->patchJson("{$url}/{$id}", $pick([['account_id' => $account->id, 'amount' => money($amount, $account->currency), 'lines' => $lines], ['from_account_id' => $account->id], ['to_account_id' => $account->id, 'amount' => money($amount, $account->currency)]])),
            7 => $client->patchJson("{$url}/{$id}", $pick([['type' => 'income'], ['type' => 'expense'], ['occurred_on' => $day], ['description' => 'x']])),
            8 => $client->postJson("{$url}/{$id}/post"),
            9 => $client->postJson("{$url}/{$id}/void", ['reason' => 'x']),
            10 => $client->deleteJson("{$url}/{$id}"),
            11 => $client->postJson("{$url}/bulk", ['ids' => array_values(array_unique([$id, $pick($ids) ?? $id])), 'action' => $action = $pick(['post', 'submit', 'void', 'delete', 'add_tags']), ...($action === 'void' ? ['reason' => 'x'] : []), ...($action === 'add_tags' ? ['tag_ids' => [$tag->id]] : [])]),
            12 => $client->patchJson("/api/v1/accounts/{$account->id}", ['visibility' => $pick(['private', 'workspace'])]),
        };
        expect($response->status())->toBeLessThan(500, "Step {$step} of seed {$seed}: ".$response->getContent());
        $response->assertContract();
        $answers[] = $response->status();
        Transactions::assertBalanced($workspace);
    }

    // It did something.
    expect(count(array_filter($answers, fn (int $status) => $status < 300)))->toBeGreaterThan(20);
    Tenants::within($workspace, function () {
        foreach (Transaction::query()->with(['account', 'legs'])->get() as $transaction) {
            expect([$transaction->visibility, $transaction->owner_user_id])->toBe([$transaction->account->visibility, $transaction->account->owner_user_id]);
            if ($transaction->isTransfer()) {
                expect($transaction->legs)->toHaveCount(2)->and($transaction->legs->pluck('status')->unique())->toHaveCount(1)
                    ->and($transaction->legs->pluck('base_amount')->unique())->toHaveCount(1)->and($transaction->legs->pluck('occurred_on')->unique())->toHaveCount(1);
            }
        }
    });
})->with(range(1, 12));
