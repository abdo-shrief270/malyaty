<?php

use App\Modules\Accounts\Models\Account;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Onboarding\Models\OnboardingResponse;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;

beforeEach(function () {
    $this->user = User::factory()->create(['locale' => 'en']);
    $this->complete = fn (array $answers = [], array $headers = []) => $this->actingAs($this->user)->postJson('/api/v1/onboarding/complete', [
        'purpose' => 'personal', 'currency' => 'EGP', 'accounts' => [], ...$answers,
    ], $headers);
});

it('makes the workspace with its accounts and what is in them', function () {
    $response = ($this->complete)(['purpose' => 'freelance', 'was_typed' => true, 'accounts' => [
        ['type' => 'cash', 'name' => 'Cash', 'currency' => 'EGP', 'balance' => ['amount' => 150000, 'currency' => 'EGP']],
        ['type' => 'bank', 'name' => 'Dollar account', 'currency' => 'USD', 'balance' => ['amount' => 60000, 'currency' => 'USD']],
        ['type' => 'credit_card', 'name' => 'Card', 'currency' => 'EGP', 'balance' => ['amount' => -5000, 'currency' => 'EGP']],
        ['type' => 'wallet', 'name' => 'Wallet', 'currency' => 'EGP'],
    ]])->assertCreated()->assertContract()
        ->assertJson(['data' => ['type' => 'personal', 'persona' => 'freelancer', 'name' => 'My freelance work', 'base_currency' => 'EGP', 'role' => ['key' => 'owner']]]);

    $workspace = Workspace::query()->findOrFail($response->json('data.id'));
    Tenants::within($workspace, function () {
        expect(Account::query()->orderBy('sort')->get()->map(fn (Account $a) => [$a->type, $a->currency, $a->current_balance->amount])->all())
            ->toBe([['cash', 'EGP', 150000], ['bank', 'USD', 60000], ['credit_card', 'EGP', -5000], ['wallet', 'EGP', 0]])
            ->and(Account::query()->pluck('created_by')->unique()->all())->toBe([$this->user->id])
            ->and(ActivityLog::query()->whereIn('action', ['workspace.created', 'account.created'])->count())->toBe(5);

        $kept = OnboardingResponse::query()->sole();
        expect($kept)->path->toBe('ai')->persona->toBe('freelancer')
            ->and(json_encode($kept->answers))->not->toContain('60000')->not->toContain('Dollar account');
    });
    Tenants::as($this, $this->user, $workspace)->getJson('/api/v1/me/capabilities')->assertOk()->assertJsonPath('data.modules.multi_currency.state', 'enabled');
});

it('switches on what an account calls for', function () {
    ($this->complete)(['accounts' => [['type' => 'bank', 'name' => 'Dollars', 'currency' => 'USD']]])
        ->assertCreated()->assertJsonPath('meta.modules_enabled', ['multi_currency']);
});

it('needs a name for a company only', function () {
    ($this->complete)(['purpose' => 'business'])->assertValidationFailed(['name'])->assertContract();
    ($this->complete)(['purpose' => 'business', 'name' => 'Delta'])->assertCreated()->assertJson(['data' => ['type' => 'business', 'persona' => 'business', 'name' => 'Delta']]);

    $this->withHeader('Accept-Language', 'ar');
    ($this->complete)()->assertCreated()->assertJsonPath('data.name', 'أموالي');
});

it('refuses answers that make no account, and creates nothing', function (array $answers, string $field) {
    ($this->complete)($answers)->assertValidationFailed([$field]);

    expect(Workspace::query()->count())->toBe(0);
})->with([
    'purpose' => [['purpose' => 'fun'], 'purpose'],
    'unknown currency' => [['currency' => 'XXX'], 'currency'],
    'custody' => [['accounts' => [['type' => 'custody', 'name' => 'A', 'currency' => 'EGP']]], 'accounts.0.type'],
    'other currency in the balance' => [['accounts' => [['type' => 'cash', 'name' => 'A', 'currency' => 'EGP', 'balance' => ['amount' => 1, 'currency' => 'USD']]]], 'accounts.0.balance'],
    'a card with money on it' => [['accounts' => [['type' => 'credit_card', 'name' => 'A', 'currency' => 'EGP', 'balance' => ['amount' => 1, 'currency' => 'EGP']]]], 'accounts.0.balance'],
    'not in minor units' => [['accounts' => [['type' => 'cash', 'name' => 'A', 'currency' => 'EGP', 'balance' => ['amount' => 1.5, 'currency' => 'EGP']]]], 'accounts.0.balance'],
    'too many' => [['accounts' => array_fill(0, 11, ['type' => 'cash', 'name' => 'A', 'currency' => 'EGP'])], 'accounts'],
]);

it('makes one workspace for one key', function () {
    $first = ($this->complete)([], ['Idempotency-Key' => 'abc'])->assertCreated()->json('data.id');

    expect(($this->complete)([], ['Idempotency-Key' => 'abc'])->assertCreated()->json('data.id'))->toBe($first)
        ->and(Workspace::query()->count())->toBe(1);
});
