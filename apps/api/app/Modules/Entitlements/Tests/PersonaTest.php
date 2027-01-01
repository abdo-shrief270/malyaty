<?php

use App\Modules\Entitlements\Models\Plan;
use App\Modules\Entitlements\Models\WorkspaceModule;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;

// Who a workspace is for decides what its members start with. The keys are those of the real modules.
beforeEach(function () {
    $this->capabilities = fn (Workspace $workspace, $user = null) => Tenants::as($this, $user ?? $workspace->owner, $workspace)->getJson('/api/v1/me/capabilities')->assertOk()->assertContract();
    $this->freelancer = Tenants::workspace(null, ['persona' => 'freelancer']);
});

it('starts a freelancer with projects, invoices and more than one currency', function () {
    $answer = ($this->capabilities)($this->freelancer);

    expect($answer->json('quick_actions'))->toBe(['transaction.expense', 'transaction.income', 'invoice.create'])
        ->and(array_slice(array_column($answer->json('nav'), 'key'), 0, 6))->toBe(['dashboard', 'transactions', 'invoices', 'projects', 'accounts', 'dues'])
        ->and(array_slice(array_column($answer->json('widgets'), 'key'), 0, 4))->toBe(['account_balances', 'budgets', 'dues_receivable', 'dues_payable'])
        ->and(array_column($answer->json('widgets'), 'key'))->toContain('invoices_unpaid')
        ->and(array_unique(array_map(fn (string $module) => $answer->json("modules.{$module}.state"), ['assistant', 'multi_currency', 'projects', 'invoicing', 'scheduled', 'budgets', 'goals', 'people_ledger', 'forecast', 'calendar', 'planning'])))->toBe(['enabled'])
        ->and($answer->json('modules.time_tracking.state'))->toBe('available')->and($answer->json('modules.shared_expenses.state'))->toBe('available')
        ->and($answer->json('modules.cost_centers.state'))->toBe('available');
    Tenants::within($this->freelancer, fn () => expect(WorkspaceModule::query()->pluck('enabled_via')->all())->toBe(array_fill(0, 11, 'onboarding')));
});

it('starts everybody else with the three things that move money', function (string $type, string $planning, array $people) {
    $answer = ($this->capabilities)(Tenants::workspace(null, ['type' => $type]));

    expect($answer->json('quick_actions'))->toBe(['transaction.expense', 'transaction.income', 'transaction.transfer'])
        ->and(array_slice(array_column($answer->json('nav'), 'key'), 0, 5))->toBe(['dashboard', 'transactions', 'scheduled', ...$planning === 'enabled' ? ['calendar', 'forecast'] : ['accounts', 'departments']])
        ->and(array_column($answer->json('widgets'), 'key'))->toContain('dues_receivable', 'dues_payable')
        ->and($answer->json('modules.scheduled.state'))->toBe('enabled')
        ->and([$answer->json('modules.budgets.state'), $answer->json('modules.goals.state')])->toBe([$planning, $planning])
        ->and([$answer->json('modules.people_ledger.state'), $answer->json('modules.shared_expenses.state')])->toBe($people)
        ->and($answer->json('modules.multi_currency.state'))->toBe('available')->and($answer->json('modules.cost_centers.state'))->toBe('available')
        ->and([$answer->json('modules.branches.state'), $answer->json('modules.departments.state')])->toBe($type === 'business' ? ['available', 'enabled'] : ['unavailable', 'unavailable']);
})->with([['personal', 'enabled', ['enabled', 'enabled']], ['business', 'available', ['available', 'unavailable']]]);

it('leaves what a member chose', function () {
    Tenants::as($this, $this->freelancer->owner, $this->freelancer)
        ->putJson('/api/v1/me/ui-prefs', ['nav_order' => ['reports'], 'quick_actions' => ['transaction.transfer', 'dues.receivable']])->assertOk();

    $answer = ($this->capabilities)($this->freelancer);
    expect($answer->json('quick_actions'))->toBe(['transaction.transfer', 'dues.receivable'])
        ->and(array_slice(array_column($answer->json('nav'), 'key'), 0, 3))->toBe(['reports', 'dashboard', 'transactions']);
});

it('follows another persona at once, and switches nothing on or off', function () {
    $workspace = Tenants::workspace();
    ($this->capabilities)($workspace);
    Tenants::as($this, $workspace->owner, $workspace)->patchJson("/api/v1/workspaces/{$workspace->id}", ['persona' => 'freelancer'])->assertOk();

    $answer = ($this->capabilities)($workspace);
    expect($answer->json('quick_actions'))->toContain('dues.receivable')->not->toContain('transaction.transfer')
        ->and($answer->json('modules.multi_currency.state'))->toBe('available');
});

it('offers to note an amount only to who may', function () {
    $workspace = $this->freelancer;
    $clerk = Tenants::member($workspace, Tenants::role($workspace, 'Clerk', ['contacts.view', 'contacts.create', 'dues.view']));

    expect(($this->capabilities)($workspace, Tenants::member($workspace, Role::VIEWER))->json('quick_actions'))->toBe([])
        ->and(($this->capabilities)($workspace, $clerk)->json('quick_actions'))->toBe([])
        ->and(($this->capabilities)($workspace, Tenants::member($workspace))->json('quick_actions'))->toContain('invoice.create')->not->toContain('dues.receivable');
});

it('makes the workspace without a module its plan does not have', function () {
    Plan::default()->update(['modules' => []]);

    $workspace = Tenants::workspace(null, ['persona' => 'freelancer']);
    expect(($this->capabilities)($workspace)->json('modules.multi_currency.state'))->toBe('unavailable');
});
