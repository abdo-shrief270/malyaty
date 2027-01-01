<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/../../Reports/Tests/Helpers.php';

it('adds up what came in and went out in each branch', function () {
    Carbon::setTestNow('2027-01-20 10:00:00');
    $workspace = Tenants::workspace(attributes: ['type' => 'business', 'base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($workspace, 'branches', 'multi_currency');
    [$till, $bank, $dollars] = [Accounts::make($workspace), Accounts::make($workspace), Accounts::make($workspace, ['currency' => 'USD'])];
    [$downtown, $nasr, $closed, $old] = array_map(fn (string $name) => companyBranch($workspace, $name), ['Downtown', 'Nasr City', 'Closed', 'Old']);
    $client = Tenants::as($this, $workspace->owner, $workspace);
    $in = ['branch_id' => $downtown->id];

    Transactions::income($workspace, $till, 84000, $in);
    // Two lines are one entry of one branch.
    Transactions::expense($workspace, $till, 60000, [...$in, 'lines' => [['amount' => Money::of(20000, 'EGP')], ['amount' => Money::of(40000, 'EGP')]]]);
    Transactions::expense($workspace, $dollars, 20, [...$in, 'fx_typed' => ['rate' => '50', 'per' => 'USD']]);
    Transactions::expense($workspace, $bank, 7000, ['branch_id' => $nasr->id]);
    Transactions::expense($workspace, $bank, 300, ['branch_id' => $closed->id]);
    Transactions::income($workspace, $bank, 50);
    Transactions::expense($workspace, $bank, 9);
    // None of these: a draft, a transfer, a loan, another month, a cancelled one.
    Transactions::expense($workspace, $till, 1, [...$in, 'status' => 'draft']);
    Transactions::transfer($workspace, $till, $bank, 2, $in);
    Transactions::expense($workspace, $till, 4, [...$in, 'lines' => [['category_id' => handedOver($workspace)->id]]]);
    Transactions::income($workspace, $till, 8, [...$in, 'occurred_on' => '2026-12-31']);
    $client->postJson('/api/v1/transactions/'.Transactions::expense($workspace, $till, 16, $in)->id.'/void', ['reason' => 'x'])->assertOk();
    foreach ([$closed, $old] as $branch) {
        $client->patchJson("/api/v1/branches/{$branch->id}", ['is_archived' => true])->assertOk();
    }

    $read = fn (string $query = '') => $client->getJson("/api/v1/branches/summary{$query}")->assertOk()->assertContract()->json('data');
    $flow = fn (array $flow) => array_column($flow, 'amount');
    $month = $read();
    expect($month['period'])->toBe(['from' => '2027-01-01', 'to' => '2027-01-31'])
        // An archived one is there while it has something in the period.
        ->and(array_map(fn (array $row) => [$row['branch']['name'], ...$flow($row['flow'])], $month['branches']))
        ->toBe([['Downtown', 84000, 61000, 23000], ['Nasr City', 0, 7000, -7000], ['Closed', 0, 300, -300]])
        ->and($flow($month['without']))->toBe([50, 9, 41])
        ->and($month['without']['in'])->toBe(money(50));
    // The custom report by branch has the same numbers.
    $report = $client->postJson('/api/v1/reports/custom', ['show' => 'flow', 'by' => 'branch', 'from' => '2027-01-01', 'to' => '2027-01-31'])->assertOk()->assertContract()->json('data');
    expect(collect($report['entries'])->mapWithKeys(fn (array $entry) => [$entry['name'] => $entry['amount']['amount']])->all())
        ->toEqual(['Downtown' => 23000, 'Nasr City' => -7000, 'Closed' => -300, 'Without a branch' => 41]);
    // Together what the reports count.
    $expenses = $client->getJson('/api/v1/reports/by-category?type=expense&from=2027-01-01&to=2027-01-31')->assertOk()->json('data.total.amount');
    expect($expenses)->toBe(61000 + 7000 + 300 + 9);

    $december = $read('?from=2026-12-01&to=2026-12-31');
    expect(array_map(fn (array $row) => $flow($row['flow']), $december['branches']))->toBe([[8, 0, 8], [0, 0, 0]])->and($flow($december['without']))->toBe([0, 0, 0]);
    $client->getJson('/api/v1/branches/summary?from=2027-02-01&to=2027-01-01')->assertValidationFailed(['to'])->assertContract();
    Transactions::assertBalanced($workspace);
});
