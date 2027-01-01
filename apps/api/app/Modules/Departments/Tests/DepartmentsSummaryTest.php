<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/../../Reports/Tests/Helpers.php';

it('adds up what each department spent, alone and with its parts, and every line once', function () {
    Carbon::setTestNow('2027-01-20 10:00:00');
    $workspace = Tenants::workspace(attributes: ['type' => 'business', 'base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($workspace, 'departments', 'multi_currency');
    [$account, $dollars] = [Accounts::make($workspace), Accounts::make($workspace, ['currency' => 'USD'])];
    [$office, $sales, $warehouse, $closed, $old] = array_map(fn (string $name) => companyDepartment($workspace, $name), ['Office', 'Sales', 'Warehouse', 'Closed', 'Old']);
    [$events, $marketing] = [companyDepartment($workspace, 'Events', $sales), companyDepartment($workspace, 'Marketing', $sales)];
    $client = Tenants::as($this, $workspace->owner, $workspace);
    $spend = fn (array $parts, array $data = [], $from = null) => Transactions::expense($workspace, $from ?? $account, array_sum(array_column($parts, 1)), ['lines' => array_map(
        fn (array $part) => ['department_id' => $part[0]?->id, 'amount' => Money::of($part[1], ($from ?? $account)->currency), ...$part[2] ?? []], $parts), ...$data]);

    // One expense split over two departments, and a part of it for none.
    $spend([[$sales, 44000], [$marketing, 17000], [null, 5]]);
    $spend([[$marketing, 20]], ['fx_typed' => ['rate' => '50', 'per' => 'USD']], $dollars);
    $spend([[$warehouse, 34000]]);
    $spend([[$office, 20000]]);
    $spend([[$closed, 10]]);
    // None of these: a draft, a loan, another month, an income.
    $spend([[$sales, 1]], ['status' => 'draft']);
    $spend([[$sales, 2, ['category_id' => handedOver($workspace)->id]]]);
    $spend([[$sales, 4]], ['occurred_on' => '2026-12-31']);
    Transactions::income($workspace, $account, 8, ['lines' => [['department_id' => $sales->id]]]);
    foreach ([$closed, $old] as $department) {
        $client->patchJson("/api/v1/departments/{$department->id}", ['is_archived' => true])->assertOk();
    }

    $read = fn (string $query = '') => $client->getJson("/api/v1/departments/summary{$query}")->assertOk()->assertContract()->json('data');
    $month = $read();
    expect($month['period'])->toBe(['from' => '2027-01-01', 'to' => '2027-01-31'])
        // The largest first, each with its parts behind it. An archived one is there while it has something.
        ->and(array_map(fn (array $row) => [$row['department']['name'], $row['own_amount']['amount'], $row['amount']['amount']], $month['departments']))
        ->toBe([['Sales', 44000, 62000], ['Marketing', 18000, 18000], ['Events', 0, 0], ['Warehouse', 34000, 34000], ['Office', 20000, 20000], ['Closed', 10, 10]])
        ->and([$month['without'], $month['total']])->toBe([money(5), money(44000 + 18000 + 5 + 34000 + 20000 + 10)]);
    expect($client->getJson('/api/v1/reports/by-category?type=expense&from=2027-01-01&to=2027-01-31')->assertOk()->json('data.total'))->toBe($month['total'])
        ->and($read('?from=2026-12-01&to=2026-12-31')['total'])->toBe(money(4));
    // The custom report by department has the own amount of each.
    $report = $client->postJson('/api/v1/reports/custom', ['show' => 'spending', 'by' => 'department', 'from' => '2027-01-01', 'to' => '2027-01-31'])->assertOk()->assertContract()->json('data');
    expect(collect($report['entries'])->mapWithKeys(fn (array $entry) => [$entry['name'] => $entry['amount']['amount']])->all())
        ->toEqual(['Sales' => 44000, 'Marketing' => 18000, 'Warehouse' => 34000, 'Office' => 20000, 'Closed' => 10, 'Without a department' => 5]);
    $client->getJson('/api/v1/departments/summary?from=x')->assertValidationFailed(['from'])->assertContract();
});
