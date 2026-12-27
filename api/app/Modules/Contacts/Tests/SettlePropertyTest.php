<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Models\DuePayment;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;
use Random\Engine\Mt19937;
use Random\Randomizer;

require_once __DIR__.'/../../Transactions/Tests/Helpers.php';

/**
 * Whatever two members do over the API with dues, their payments, the transactions and the accounts, in any order, wrong or
 * right: every due is settled by its posted payments, and every balance is what is posted. The seed is in the name of the
 * test, so a failure can be run again.
 */
it('keeps every due equal to what is paid', function (int $seed) {
    $random = new Randomizer(new Mt19937($seed));
    $pick = fn (array $from) => $from === [] ? '01jabcdefghjkmnpqrstvwxyz0' : $from[$random->getInt(0, count($from) - 1)];
    Carbon::setTestNow('2026-03-15 10:00:00');
    Rates::feed('2026-03-01', ['EGP' => '50']);
    $workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    $users = [$workspace->owner, Tenants::member($workspace, 'admin')];
    $contacts = [contactOf($workspace, 'A'), contactOf($workspace, 'B')];
    $accounts = [
        Accounts::make($workspace, ['name' => 'A'], 100000), Accounts::make($workspace, ['name' => 'B', 'currency' => 'USD'], 5000),
        Accounts::make($workspace, ['name' => 'C', 'visibility' => 'private'], as: $users[1]), Accounts::make($workspace, ['name' => 'D'], as: $users[1]),
    ];
    foreach (['receivable', 'receivable', 'payable'] as $n => $direction) {
        Tenants::as($this, $users[0], $workspace)->postJson('/api/v1/dues', dueData($contacts[$n % 2], 5000, $n === 1 ? 'USD' : 'EGP', ['direction' => $direction]))->assertCreated();
    }
    $answers = [];

    for ($step = 0; $step < 90; $step++) {
        $client = Tenants::as($this, $user = $pick($users), $workspace);
        [$transactions, $dues, $payments] = Tenants::within($workspace, fn () => [
            Transaction::query()->visibleTo($user)->orderBy('id')->pluck('id')->all(), Due::query()->orderBy('id')->get()->all(), DuePayment::query()->orderBy('id')->get()->all(),
        ]);
        [$account, $due, $id, $payment] = [$pick($accounts), $pick($dues), $pick($transactions), $pick($payments)];
        if (is_string($due)) {
            $client->postJson('/api/v1/dues', dueData($pick($contacts), 5000))->assertCreated();

            continue;
        }
        $amount = $random->getInt(1, 4000);
        $status = $pick(['posted', 'posted', 'draft', 'pending']);
        $url = "/api/v1/dues/{$due->id}";

        $action = $random->getInt(0, 17);
        $response = match ($action) {
            0, 1, 2, 3 => $client->postJson("{$url}/settle", ['account_id' => $account->id, 'status' => $status, ...($random->getInt(0, 3) === 0 ? [] : ['amount' => money($amount, $due->currency)]), ...($account->currency === $due->currency ? [] : ['paid' => money($random->getInt(1, 9999), $account->currency)])]),
            4, 5, 6 => $client->postJson("{$url}/settle", ['transaction_id' => $id, ...($random->getInt(0, 3) === 0 ? [] : ['amount' => money($amount, $due->currency)])]),
            7 => is_string($payment) ? $client->deleteJson("{$url}/payments/{$payment}") : $client->deleteJson("/api/v1/dues/{$payment->due_id}/payments/{$payment->id}"),
            8 => $client->patchJson($url, $pick([['is_cancelled' => true], ['is_cancelled' => false], ['direction' => 'payable'], ['contact_id' => $pick($contacts)->id], ['amount' => money(5000, 'USD')]])),
            9 => $client->patchJson($url, ['amount' => money($random->getInt(1, 9000), $due->currency)]),
            10 => $random->getInt(0, 2) === 0 ? $client->deleteJson($url) : $client->postJson('/api/v1/dues', dueData($pick($contacts), $amount, 'EGP', ['direction' => $pick(['payable', 'receivable'])])),
            11, 12 => $client->postJson('/api/v1/transactions', ['type' => $pick(['income', 'expense']), 'account_id' => $account->id, 'amount' => money($amount, $account->currency), 'status' => $status]),
            13 => $client->postJson("/api/v1/transactions/{$id}/post"),
            14 => $client->postJson("/api/v1/transactions/{$id}/void", ['reason' => 'x']),
            15 => $client->patchJson("/api/v1/transactions/{$id}", $pick([['amount' => money($amount)], ['contact_id' => $pick($contacts)->id], ['occurred_on' => '2026-03-10'], ['type' => 'income'], ['description' => 'x']])),
            16 => $client->postJson('/api/v1/transactions/bulk', ['ids' => array_values(array_unique([$id, $pick($transactions), $pick($transactions)])), 'action' => $bulk = $pick(['post', 'submit', 'void', 'delete']), ...($bulk === 'void' ? ['reason' => 'x'] : [])]),
            17 => $random->getInt(0, 1) === 0 ? $client->deleteJson("/api/v1/transactions/{$id}") : $client->patchJson("/api/v1/accounts/{$account->id}", ['visibility' => $pick(['private', 'workspace'])]),
        };
        expect($response->status())->toBeLessThan(500, "Step {$step} of seed {$seed}: ".$response->getContent());
        $response->assertContract();
        $answers[] = [$action, $response->status()];
        Transactions::assertBalanced($workspace);
        assertDuesAddUp($workspace);
        foreach ($users as $reader) {
            $left = Tenants::as($this, $reader, $workspace)->getJson($url);
            if ($left->status() === 200) {
                $left->assertContract();
            }
        }
    }

    // It paid something, both ways.
    $done = array_column(array_filter($answers, fn (array $answer) => $answer[1] < 300), 0);
    expect(count($done))->toBeGreaterThan(25)->and(array_intersect([0, 1, 2, 3], $done))->not->toBe([]);
})->with(range(1, 12));
