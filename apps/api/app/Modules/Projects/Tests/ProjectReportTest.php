<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;

require_once __DIR__.'/Helpers.php';

it('reports what each project brought in, cost and left, with the numbers of the project itself', function () {
    $workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    Features::enable($workspace, 'projects');
    $member = Tenants::member($workspace);
    [$site, $logo] = [projectOf($workspace, data: ['name' => 'Site']), projectOf($workspace, data: ['name' => 'Logo'])];
    [$shared, $private] = [Accounts::make($workspace), Accounts::make($workspace, ['visibility' => 'private'], as: $member)];
    Transactions::income($workspace, $shared, 9000, ['occurred_on' => '2026-01-10', 'lines' => [['project_id' => $site->id]]]);
    Transactions::expense($workspace, $shared, 1000, ['occurred_on' => '2026-02-10', 'lines' => [['amount' => Money::of(300, 'EGP'), 'project_id' => $site->id], ['amount' => Money::of(600, 'EGP'), 'project_id' => $logo->id], ['amount' => Money::of(100, 'EGP')]]]);
    Transactions::expense($workspace, $private, 50, ['occurred_on' => '2026-02-11', 'lines' => [['project_id' => $logo->id]]], $member);
    $year = 'from=2026-01-01&to=2026-12-31';

    foreach ([$workspace->owner, $member] as $user) {
        $client = fn () => Tenants::as($this, $user, $workspace);
        $report = $client()->getJson("/api/v1/reports/projects?{$year}")->assertOk()->assertContract()->json('data');
        expect($report)->toMatchArray(['show' => 'flow', 'by' => ['key' => 'project', 'name' => 'Project']])->and(array_column($report['entries'], 'name'))->toBe(['Site', 'Logo', 'No project']);
        foreach ([$site, $logo] as $at => $project) {
            $own = $client()->getJson("/api/v1/projects/{$project->id}/profitability")->json('data');
            $entry = $report['entries'][$at];
            expect([$entry['id'], $entry['income'], $entry['expense'], $entry['amount']])->toBe([$project->id, $own['income'], $own['expenses'], $own['profit']]);
        }
    }
    // The address says what it shows, whatever is sent along.
    expect(Tenants::as($this, $member, $workspace)->getJson("/api/v1/reports/projects?{$year}&by=category&show=income")->json('data.by.key'))->toBe('project');

    Tenants::as($this, Tenants::member($workspace, Tenants::role($workspace, 'No money', ['reports.view', 'projects.view'])), $workspace)->getJson('/api/v1/reports/projects')->assertApiError(403, 'forbidden')->assertContract();
    Tenants::as($this, $other = Tenants::workspace()->owner, $workspace)->getJson('/api/v1/reports/projects')->assertApiError(403, 'workspace_forbidden');
    Features::disable($workspace, 'projects');
    Tenants::as($this, $member, $workspace)->getJson('/api/v1/reports/projects')->assertApiError(403, 'module_disabled')->assertContract();
    expect(Tenants::as($this, $member, $workspace)->getJson('/api/v1/reports/groups')->json('data.*.key'))->not->toContain('project');
});
