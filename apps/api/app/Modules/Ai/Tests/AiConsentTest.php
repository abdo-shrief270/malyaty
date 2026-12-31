<?php

use App\Modules\Ai\Events\AiConsentWithdrawn;
use App\Modules\Ai\Models\AiConsent;
use App\Modules\Ai\Testing\FakeClaude;
use App\Modules\Auth\Models\User;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    $this->user = User::factory()->create();
});

it('says whether there is Claude, and whether the user agreed', function () {
    config(['services.anthropic.key' => null]);
    $this->actingAs($this->user)->getJson('/api/v1/me/ai')->assertOk()->assertContract()
        ->assertJson(['data' => ['is_available' => false, 'has_agreed' => false, 'agreed_at' => null, 'version' => 1]]);

    FakeClaude::install();
    $this->actingAs($this->user)->getJson('/api/v1/me/ai')->assertOk()->assertJsonPath('data.is_available', true);
});

it('takes the agreement, for this user only, and keeps the first day', function () {
    $this->actingAs($this->user)->putJson('/api/v1/me/ai/consent', ['version' => 1])->assertOk()->assertContract()->assertJsonPath('data.has_agreed', true);
    $first = AiConsent::query()->sole()->agreed_at;

    $this->travel(1)->days();
    $this->actingAs($this->user)->putJson('/api/v1/me/ai/consent', ['version' => 1])->assertOk();
    expect(AiConsent::query()->sole()->agreed_at->equalTo($first))->toBeTrue();

    $this->actingAs(User::factory()->create())->getJson('/api/v1/me/ai')->assertJsonPath('data.has_agreed', false);
});

it('takes no agreement to another text than the current one', function () {
    $this->actingAs($this->user)->putJson('/api/v1/me/ai/consent', [])->assertValidationFailed(['version']);
    $this->actingAs($this->user)->putJson('/api/v1/me/ai/consent', ['version' => 2])->assertApiError(409, 'ai_consent_outdated')->assertContract();

    $this->actingAs($this->user)->putJson('/api/v1/me/ai/consent', ['version' => 1])->assertOk();
    config(['ai.consent_version' => 2]);
    $this->actingAs($this->user)->getJson('/api/v1/me/ai')->assertJson(['data' => ['has_agreed' => false, 'agreed_at' => null, 'version' => 2]]);
});

it('takes it back and tells the modules that keep something', function () {
    Event::fake([AiConsentWithdrawn::class]);
    $this->actingAs($this->user)->putJson('/api/v1/me/ai/consent', ['version' => 1])->assertOk();

    $this->actingAs($this->user)->deleteJson('/api/v1/me/ai/consent')->assertOk()->assertContract()->assertJsonPath('data.has_agreed', false);

    Event::assertDispatched(fn (AiConsentWithdrawn $event) => $event->userId === $this->user->id);
    expect(AiConsent::query()->count())->toBe(0);
});
