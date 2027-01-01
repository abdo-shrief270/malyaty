<?php

use App\Modules\Ai\Models\AiJob;
use App\Modules\Ai\Models\AiSettings;
use App\Modules\Ai\Testing\FakeClaude;
use App\Modules\Auth\Models\User;
use App\Modules\Tenancy\Models\Workspace;

beforeEach(function () {
    $this->user = User::factory()->create(['display_currency' => 'EGP']);
    $this->claude = FakeClaude::install($this->user);
    $this->interpret = fn (array $body = []) => $this->actingAs($this->user)->postJson('/api/v1/onboarding/interpret', ['question' => 'purpose', 'text' => 'I am a designer', ...$body]);
    $this->form = fn (array $form) => $this->claude->gives(['purpose' => null, 'name' => null, 'currency' => null, 'accounts' => [], ...$form]);
});

it('fills in what the text says and stores nothing', function () {
    ($this->form)(['purpose' => 'freelance', 'currency' => 'EGP', 'accounts' => [
        ['type' => 'cash', 'name' => 'Cash', 'currency' => null, 'amount' => '1,500.50'],
        ['type' => 'bank', 'name' => 'Dollar account', 'currency' => 'USD', 'amount' => '600'],
        ['type' => 'credit_card', 'name' => 'Card', 'currency' => null, 'amount' => '3000'],
        ['type' => 'wallet', 'name' => 'Vodafone Cash', 'currency' => null, 'amount' => null],
    ]]);

    ($this->interpret)(['text' => 'مصمم، معايا 1500 ونص كاش'])->assertOk()->assertContract()->assertExactJson(['data' => [
        'purpose' => 'freelance', 'name' => null, 'currency' => 'EGP', 'accounts' => [
            ['type' => 'cash', 'name' => 'Cash', 'currency' => 'EGP', 'balance' => ['amount' => 150050, 'currency' => 'EGP']],
            ['type' => 'bank', 'name' => 'Dollar account', 'currency' => 'USD', 'balance' => ['amount' => 60000, 'currency' => 'USD']],
            ['type' => 'credit_card', 'name' => 'Card', 'currency' => 'EGP', 'balance' => ['amount' => -300000, 'currency' => 'EGP']],
            ['type' => 'wallet', 'name' => 'Vodafone Cash', 'currency' => 'EGP', 'balance' => null],
        ],
    ]]);

    expect(Workspace::query()->count())->toBe(0)->and(AiJob::query()->sole()->kind)->toBe('onboarding')
        ->and($this->claude->requests[0]['messages'][0]['content'])->toContain('مصمم');
});

it('tells the model the answers so far, amounts as people write them', function () {
    ($this->form)([]);
    ($this->interpret)(['question' => 'balances', 'answers' => ['purpose' => 'personal', 'currency' => 'KWD', 'accounts' => [
        ['type' => 'cash', 'name' => 'Cash', 'currency' => 'KWD', 'balance' => ['amount' => 1500, 'currency' => 'KWD']],
        ['type' => 'credit_card', 'name' => 'Card', 'currency' => 'EGP', 'balance' => ['amount' => -20050, 'currency' => 'EGP']],
    ]]])->assertOk();

    expect(json_decode($this->claude->requests[0]['messages'][0]['content'], true))->toMatchArray(['question' => 'balances', 'language' => 'en', 'usual_currency' => 'EGP', 'answers' => [
        'purpose' => 'personal', 'name' => null, 'currency' => 'KWD', 'accounts' => [
            ['type' => 'cash', 'name' => 'Cash', 'currency' => 'KWD', 'amount' => '1.500'],
            ['type' => 'credit_card', 'name' => 'Card', 'currency' => 'EGP', 'amount' => '200.50'],
        ],
    ]]);
});

it('leaves out what makes no sense', function () {
    ($this->form)(['purpose' => 'personal', 'currency' => 'ZZZ', 'accounts' => [
        ['type' => 'cash', 'name' => " My\ncash ", 'currency' => 'ZZZ', 'amount' => 'a lot'],
        ['type' => 'cash', 'name' => '  ', 'currency' => null, 'amount' => '5'],
        ['type' => 'bank', 'name' => 'Bank', 'currency' => null, 'amount' => '1.505'],
    ]]);

    ($this->interpret)()->assertOk()->assertJsonPath('data.currency', 'EGP')->assertJsonPath('data.accounts', [
        ['type' => 'cash', 'name' => 'My cash', 'currency' => 'EGP', 'balance' => null],
        ['type' => 'bank', 'name' => 'Bank', 'currency' => 'EGP', 'balance' => null],
    ]);
});

it('sends nothing before the user agreed', function () {
    $this->actingAs(User::factory()->create())->postJson('/api/v1/onboarding/interpret', ['question' => 'purpose', 'text' => 'Hi'])
        ->assertApiError(403, 'ai_consent_required')->assertContract();

    expect($this->claude->requests)->toBe([]);
});

it('says so when Claude does not answer', function () {
    $this->claude->fails(401, 'authentication_error');
    ($this->interpret)()->assertApiError(503, 'ai_unavailable')->assertContract();

    $this->claude->says('', 'refusal');
    ($this->interpret)()->assertApiError(422, 'ai_refused')->assertContract();

    AiSettings::query()->create(['id' => 1, 'is_enabled' => false]);
    ($this->interpret)()->assertApiError(503, 'ai_paused')->assertContract();

    config(['services.anthropic.key' => null]);
    ($this->interpret)()->assertApiError(503, 'ai_unavailable');
});

it('checks what it is sent', function () {
    ($this->interpret)(['text' => ''])->assertValidationFailed(['text']);
    ($this->interpret)(['text' => str_repeat('a', 1001)])->assertValidationFailed(['text']);
    ($this->interpret)(['answers' => ['accounts' => [['type' => 'cash', 'name' => 'A', 'currency' => 'EGP', 'balance' => ['amount' => 5, 'currency' => 'USD']]]]])->assertStatus(422);
});

it('answers ten times a minute', function () {
    foreach (range(1, 10) as $ignored) {
        ($this->form)([]);
        ($this->interpret)()->assertOk();
    }
    ($this->interpret)()->assertStatus(429);
});
