<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/../../Reports/Tests/Helpers.php';

it('shows what is closest to its end on the dashboard', function () {
    goToMonth('2026-12');
    $workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($workspace, 'budgets');
    $widget = fn ($user = null) => widgetFor($this, $workspace, $user ?? $workspace->owner, 'budgets');
    expect($widget())->toBe(['month' => '2026-12', 'mode' => 'none', 'days_left' => 12, 'total' => null, 'per_day' => null, 'rows' => []]);

    planBy($workspace, 'category_limit');
    $limits = [];
    $account = Accounts::make($workspace);
    foreach ([10, 95, 0, 130, 40, 60] as $n => $percent) {
        $category = categoryOf($workspace, "C{$percent}");
        $limits[] = ['category_id' => $category->id, 'amount' => money(100)];
        if ($percent > 0) {
            Transactions::expense($workspace, $account, $percent, ['lines' => [['category_id' => $category->id]]]);
        }
    }
    Tenants::as($this, $workspace->owner, $workspace)->putJson('/api/v1/budgets/category-limits', ['limits' => $limits])->assertOk();
    $data = $widget();
    expect(array_map(fn (array $row) => [$row['type'], $row['category']['name'], $row['percent'], $row['thresholds_passed']], $data['rows']))->toBe([
        ['category', 'C130', 130, [80, 100]], ['category', 'C95', 95, [80]], ['category', 'C60', 60, []], ['category', 'C40', 40, []], ['category', 'C10', 10, []],
    ])->and(usageOf($data['total']))->toBe([600, 0, 335, 265, 55])->and($data['per_day'])->toBe(money(22));

    planBy($workspace, 'envelope');
    Tenants::as($this, $workspace->owner, $workspace)->putJson('/api/v1/envelopes', ['envelopes' => array_slice($limits, 0, 2)])->assertOk();
    expect(array_map(fn (array $row) => [$row['type'], $row['id'], $row['percent']], $widget()['rows']))->toBe([['category', $limits[1]['category_id'], 95], ['category', $limits[0]['category_id'], 10]]);
    planBy($workspace, 'percentage', ['needs' => 50, 'wants' => 30, 'savings' => 20]);
    expect(array_map(fn (array $row) => [$row['type'], $row['id'], $row['category']], $widget()['rows']))->toEqualCanonicalizing([['budget_group', 'needs', null], ['budget_group', 'wants', null], ['budget_group', 'savings', null]]);
});
