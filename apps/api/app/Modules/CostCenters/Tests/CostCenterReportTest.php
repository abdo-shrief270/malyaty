<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;

require_once __DIR__.'/Helpers.php';

it('reports what each car or asset cost, with the number of its own page', function () {
    $workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    Features::enable($workspace, 'cost_centers');
    $member = Tenants::member($workspace);
    [$car, $house] = [carOf($workspace, ['name' => 'Car']), carOf($workspace, ['name' => 'House'])];
    [$shared, $private] = [Accounts::make($workspace), Accounts::make($workspace, ['visibility' => 'private'], as: $member)];
    foreach ([[$car, 700], [$car, 5], [$house, 900]] as [$for, $amount]) {
        Transactions::expense($workspace, $shared, $amount, ['occurred_on' => '2026-02-10', 'lines' => [['cost_center_id' => $for->id]]]);
    }
    Transactions::expense($workspace, $private, 500, ['occurred_on' => '2026-02-10', 'lines' => [['cost_center_id' => $car->id]]], $member);
    $year = 'from=2026-01-01&to=2026-12-31';

    foreach ([[$workspace->owner, ['House', 'Car']], [$member, ['Car', 'House']]] as [$user, $order]) {
        $report = Tenants::as($this, $user, $workspace)->getJson("/api/v1/reports/cost-centers?{$year}")->assertOk()->assertContract()->json('data');
        expect($report)->toMatchArray(['show' => 'spending', 'by' => ['key' => 'cost_center', 'name' => 'Car or asset']])->and(array_column($report['entries'], 'name'))->toBe($order);
        foreach ($report['entries'] as $entry) {
            expect($entry['amount'])->toBe(Tenants::as($this, $user, $workspace)->getJson("/api/v1/cost-centers/{$entry['id']}/summary?{$year}")->json('data.cost'));
        }
    }

    Tenants::as($this, Tenants::member($workspace, Tenants::role($workspace, 'No money', ['reports.view', 'cost_centers.view'])), $workspace)->getJson('/api/v1/reports/cost-centers')->assertApiError(403, 'forbidden')->assertContract();
    Features::disable($workspace, 'cost_centers');
    Tenants::as($this, $member, $workspace)->getJson('/api/v1/reports/cost-centers')->assertApiError(403, 'module_disabled');
});
