<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Ai\Models\AiConsent;
use App\Modules\Ai\Support\AiConsents;
use App\Modules\Entitlements\Models\ModulePause;
use App\Modules\Entitlements\Support\WorkspaceEntitlements;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Holdings\Testing\Metals;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;

require_once __DIR__.'/WorkHelpers.php';

// What the chat and the insights do while a feature they look into is paused or off, and that zakat is in no insight either way.

/** As an admin does for everybody. */
function pausedModules(string ...$keys): void
{
    foreach ($keys as $key) {
        ModulePause::query()->create(['module_key' => $key, 'message_en' => 'Back at noon', 'paused_at' => now()]);
    }
    app(WorkspaceEntitlements::class)->forget();
}

beforeEach(function () {
    $this->travelTo('2027-02-09 12:00:00');
    working($this);
    Features::enable($this->workspace, 'scheduled', 'cost_centers', 'credit_cards', 'budgets', 'goals', 'holdings', 'zakat', 'forecast', 'projects');
    $this->facts = function (?object $as = null): string {
        $this->claude->gives(['headline' => 'Calm.', 'points' => [['tone' => 'plain', 'title' => 'Giving', 'text' => 'You gave.', 'amount' => null]]]);
        api($this, $as)->postJson('/api/v1/assistant/insights', ['month' => '2027-02'])->assertOk()->assertJsonPath('data.status', 'done');

        return array_last($this->claude->requests)['messages'][0]['content'];
    };
    $this->category = fn (string $name): array => array_find(read($this, 'categories?limit=100&filter[kind]=expense'), fn (array $one): bool => $one['name'] === $name);
});

it('goes on while a feature it only looks into is paused', function (string $module) {
    $expense = Transactions::expense($this->workspace, $this->cash, 1000);
    $visa = Accounts::make($this->workspace, ['name' => 'Visa', 'type' => 'credit_card', 'currency' => 'EGP'], -5000);
    $car = made($this, 'cost-centers', ['type' => 'vehicle', 'name' => 'Nissan']);
    made($this, 'budgets', ['scope_type' => 'cost_center', 'scope_id' => $car['id'], 'amount' => egp(50000)]);
    pausedModules($module);

    $this->claude->says('Hello.');
    expect(say($this, 'Hi')['status'])->toBe('done')
        ->and(rows(proposed($this, 'change_transaction', ['transaction_id' => $expense->id, 'amount' => '20'])['card']))->toHaveKey('Amount')
        ->and(proposed($this, 'remove_transaction', ['transaction_id' => $expense->id, 'reason' => 'Twice'])['card']['is_danger'])->toBeTrue()
        ->and(proposed($this, 'record_transfer', ['from_account_id' => $this->cash->id, 'to_account_id' => $visa->id, 'amount' => '20'])['card']['amount'])->toBe(egp(2000))
        ->and(($this->facts)())->toContain('"spending"');
})->with(['cost_centers', 'credit_cards', 'zakat', 'goals', 'budgets', 'scheduled', 'holdings', 'projects', 'forecast']);

it('says nothing of zakat in an insight, whoever asks and whatever is off', function (string $case) {
    Metals::own($this->workspace, '2027-02-09', 620000);
    Accounts::make($this->workspace, ['name' => 'Bank', 'type' => 'bank', 'currency' => 'EGP'], 99900000);
    $as = null;
    if ($case === 'never on') {
        Features::disable($this->workspace, 'zakat');
        Transactions::expense($this->workspace, $this->cash, 12300, ['lines' => [['category_id' => ($this->category)('Zakat')['id']]]]);
    } else {
        api($this)->putJson('/api/v1/zakat/profile', ['hawl_starts_on' => '2026-02-18'])->assertOk();
        $year = made($this, 'zakat/calculate', []);
        made($this, "zakat/calculations/{$year['id']}/pay", ['account_id' => $this->cash->id, 'amount' => egp(12300)]);
    }
    api($this)->putJson('/api/v1/workspace/budget-mode', ['mode' => 'category_limit'])->assertOk();
    made($this, 'budgets', ['scope_type' => 'category', 'scope_id' => ($this->category)('Food')['id'], 'amount' => egp(88800)]);
    foreach (['Zakat', 'Zakat and charity'] as $name) {
        made($this, 'budgets', ['scope_type' => 'category', 'scope_id' => ($this->category)($name)['id'], 'amount' => egp(77700)]);
    }
    match ($case) {
        'off' => Features::disable($this->workspace, 'zakat'),
        'paused' => pausedModules('zakat'),
        default => null,
    };
    if ($case === 'a role without it') {
        $as = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Clerk', ['assistant.view', 'transactions.view', 'accounts.view', 'categories.view', 'reports.view', 'budgets.view']));
        AiConsent::query()->create(['user_id' => $as->id, 'version' => AiConsents::version(), 'agreed_at' => now()]);
    }
    $food = Transactions::expense($this->workspace, $this->cash, 4500, ['lines' => [['category_id' => ($this->category)('Food')['id']]]]);

    // All of the month is right, and that is all there is.
    expect($food->amount->amount)->toBe(4500)->and(($this->facts)($as))->toContain('168.00 EGP')->toContain('"Food"')->toContain('888.00')->not->toMatch('/zakat/i')->not->toContain('123.00')->not->toContain('777.00');

    // What else was given is a line without it.
    Transactions::expense($this->workspace, $this->cash, 2500, ['lines' => [['category_id' => ($this->category)('Charity')['id']]]]);
    expect(($this->facts)($as))->toContain('"Zakat and charity"')->toContain('25.00 EGP')->not->toContain('"Zakat"')->not->toContain('123.00')->not->toContain('148.00')->not->toContain('777.00');

    // However the month is planned.
    foreach ([['mode' => 'envelope'], ['mode' => 'percentage', 'targets' => ['needs' => 50, 'wants' => 30, 'savings' => 20]]] as $plan) {
        api($this)->putJson('/api/v1/workspace/budget-mode', $plan)->assertOk();
        expect(($this->facts)($as))->toContain("\"way\":\"{$plan['mode']}\"")->not->toContain('"Zakat"')->not->toContain('123.00');
    }
})->with(['on', 'never on', 'off', 'paused', 'a role without it']);
