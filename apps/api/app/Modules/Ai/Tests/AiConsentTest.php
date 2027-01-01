<?php

use App\Modules\Ai\Models\AiConsent;
use App\Modules\Ai\Support\AiConsents;
use App\Modules\Ai\Testing\FakeClaude;
use App\Modules\Auth\Models\User;

beforeEach(function () {
    $this->user = User::factory()->create();
});

it('says whether there is Claude, and whether the user agreed', function () {
    config(['services.anthropic.key' => null]);
    $this->actingAs($this->user)->getJson('/api/v1/me/ai')->assertOk()->assertContract()
        ->assertJson(['data' => ['is_available' => false, 'has_agreed' => false, 'agreed_before' => false, 'agreed_at' => null, 'version' => AiConsents::version()]]);

    FakeClaude::install();
    $this->actingAs($this->user)->getJson('/api/v1/me/ai')->assertOk()->assertJsonPath('data.is_available', true);
});

it('takes the agreement, for this user only, and keeps the first day', function () {
    $this->actingAs($this->user)->putJson('/api/v1/me/ai/consent', ['version' => AiConsents::version()])->assertOk()->assertContract()->assertJsonPath('data.has_agreed', true);
    $first = AiConsent::query()->sole()->agreed_at;

    $this->travel(1)->days();
    $this->actingAs($this->user)->putJson('/api/v1/me/ai/consent', ['version' => AiConsents::version()])->assertOk();
    expect(AiConsent::query()->sole()->agreed_at->equalTo($first))->toBeTrue();

    $this->actingAs(User::factory()->create())->getJson('/api/v1/me/ai')->assertJsonPath('data.has_agreed', false);
});

it('takes no agreement to another text than the current one', function () {
    $this->actingAs($this->user)->putJson('/api/v1/me/ai/consent', [])->assertValidationFailed(['version']);
    $this->actingAs($this->user)->putJson('/api/v1/me/ai/consent', ['version' => AiConsents::version() + 1])->assertApiError(409, 'ai_consent_outdated')->assertContract();

    $this->actingAs($this->user)->putJson('/api/v1/me/ai/consent', ['version' => AiConsents::version()])->assertOk();
});

it('asks again when the text has changed, and keeps what hangs on the agreement', function () {
    $old = AiConsents::version();
    $this->actingAs($this->user)->putJson('/api/v1/me/ai/consent', ['version' => $old])->assertOk()->assertJsonPath('data.agreed_before', false);
    $row = AiConsent::query()->sole();

    config(['ai.consent_version' => $old + 1]);
    $this->actingAs($this->user)->getJson('/api/v1/me/ai')->assertContract()
        ->assertJson(['data' => ['has_agreed' => false, 'agreed_before' => true, 'agreed_at' => null, 'version' => $old + 1]]);

    $this->travel(1)->days();
    $this->actingAs($this->user)->putJson('/api/v1/me/ai/consent', ['version' => $old + 1])->assertOk()
        ->assertJson(['data' => ['has_agreed' => true, 'agreed_before' => false]]);
    // The same row: a chat goes with it, so another one would mean that they are gone.
    $now = AiConsent::query()->sole();
    expect($now->id)->toBe($row->id)->and($now->agreed_at->gt($row->agreed_at))->toBeTrue();
});

it('takes it back', function () {
    $this->actingAs($this->user)->putJson('/api/v1/me/ai/consent', ['version' => AiConsents::version()])->assertOk();

    $this->actingAs($this->user)->deleteJson('/api/v1/me/ai/consent')->assertOk()->assertContract()->assertJsonPath('data.has_agreed', false);

    expect(AiConsent::query()->count())->toBe(0);
});
