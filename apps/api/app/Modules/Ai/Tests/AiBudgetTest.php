<?php

use App\Modules\Admin\Actions\GrantSuperAdmin;
use App\Modules\Ai\Actions\ChangeAiSettings;
use App\Modules\Ai\Models\AiJob;
use App\Modules\Ai\Models\AiSettings;
use App\Modules\Ai\Notifications\AiLimitEmail;
use App\Modules\Ai\Support\AiBudget;
use App\Modules\Ai\Support\AiFailed;
use App\Modules\Ai\Support\AiGateway;
use App\Modules\Ai\Support\AiRequest;
use App\Modules\Ai\Testing\FakeClaude;
use App\Modules\Auth\Models\User;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    Notification::fake();
    // Noon in Cairo.
    $this->travelTo('2026-12-15 10:00:00');
    $this->user = User::factory()->create();
    $this->admin = User::factory()->create(['locale' => 'ar']);
    app(GrantSuperAdmin::class)->handle($this->admin);
    $this->change = fn (array $data) => app(ChangeAiSettings::class)->handle($this->admin, $data);
    $this->spend = fn (int $micros, string $at = '2026-12-15 09:00:00') => AiJob::query()->create(['user_id' => $this->user->id, 'kind' => 'assistant', 'status' => 'done',
        'model' => 'claude-opus-5-6', 'cost_micros' => $micros, 'created_at' => $at]);
    // One call costs 1600 micros.
    $this->ask = fn () => app(AiGateway::class)->ask(new AiRequest('assistant', $this->user->id, null, 'Be short.', [['role' => 'user', 'content' => 'Hello']]));
    $this->because = fn () => app(AiBudget::class)->pausedBecause();
    $this->sent = fn (bool $isReached): int => Notification::sent($this->admin, AiLimitEmail::class, fn (AiLimitEmail $email) => $email->isReached === $isReached)->count();
});

it('answers everybody until a super-admin decides otherwise', function () {
    ($this->spend)(900_000_000);
    expect(($this->because)())->toBeNull();
    $this->actingAs($this->user)->getJson('/api/v1/me/ai')->assertOk()->assertContract()->assertJsonPath('data.is_paused', false);
});

it('asks nobody while it is switched off', function () {
    $claude = FakeClaude::install($this->user)->says('Hi');
    ($this->change)(['is_enabled' => false]);

    expect(($this->because)())->toBe('off')
        ->and($this->ask)->toThrow(fn (AiFailed $e) => expect($e->reason)->toBe(AiFailed::PAUSED))
        ->and($claude->requests)->toBe([])
        // Nobody was asked, so it is no failure of Claude.
        ->and(AiJob::query()->count())->toBe(0);
    $this->actingAs($this->user)->getJson('/api/v1/me/ai')->assertOk()->assertContract()->assertJson(['data' => ['is_available' => true, 'is_paused' => true, 'has_agreed' => true]]);

    ($this->change)(['is_enabled' => true]);
    expect(($this->ask)()->text)->toBe('Hi');
});

it('stops at the limit, and starts again with the month in Cairo', function () {
    ($this->change)(['monthly_limit_micros' => 1_000_000]);
    // The last minutes of November in Cairo, and the first of December.
    ($this->spend)(5_000_000, '2026-11-30 21:59:00');
    ($this->spend)(998_400, '2026-11-30 22:01:00');
    $claude = FakeClaude::install()->says('One more')->says('In January');

    expect(($this->ask)()->text)->toBe('One more')
        // The sum is new after a call, not a minute later.
        ->and($this->ask)->toThrow(AiFailed::class)
        ->and(($this->because)())->toBe('limit')
        ->and($claude->requests)->toHaveCount(1);

    $this->travelTo('2026-12-31 21:59:00');
    expect(($this->because)())->toBe('limit');
    $this->travelTo('2026-12-31 22:00:00');
    expect(($this->because)())->toBeNull()->and(($this->ask)()->text)->toBe('In January');
});

it('counts a call whose price it does not know at the dearest price it does', function () {
    ($this->change)(['monthly_limit_micros' => 1_000_000]);
    config(['ai.model' => 'claude-brand-new', 'ai.prices' => ['claude-a' => [5.0, 15.0, 0.20], 'claude-b' => [4.0, 20.0, 0.20]]]);
    FakeClaude::install()->says('1')->says('2');
    $call = fn (array $with) => AiJob::query()->create(['user_id' => $this->user->id, 'kind' => 'assistant', 'status' => 'done', 'model' => 'claude-brand-new', 'created_at' => now(), ...$with]);

    // 100,000 × $5 and 15,000 × $20 for a million, beside 190,000 that are known.
    $call(['input_tokens' => 100_000, 'output_tokens' => 15_000]);
    ($this->spend)(190_000);
    // Nobody knows what this one used.
    $call(['status' => 'failed', 'error' => 'timeout']);
    // 1,100 × $5 and 50 × $20: 6,500 for each.
    ($this->ask)();
    expect(($this->because)())->toBeNull()->and([($this->sent)(false), ($this->sent)(true)])->toBe([1, 0]);

    ($this->spend)(3_000);
    expect(($this->ask)()->text)->toBe('2')->and(($this->because)())->toBe('limit')->and([($this->sent)(false), ($this->sent)(true)])->toBe([1, 1]);
    Notification::assertSentTo($this->admin, AiLimitEmail::class, fn (AiLimitEmail $email) => $email->isReached && $email->spentMicros === 1_006_000);

    config(['ai.prices' => []]);
    app(AiBudget::class)->watch();
    expect(($this->because)())->toBeNull();
});

it('is no fault for the error log that Claude is stopped', function () {
    $isLogged = fn (string $reason): array => array_map(app(ExceptionHandler::class)->shouldReport(...), [new AiFailed($reason), (new AiFailed($reason))->toApi()]);

    expect($isLogged(AiFailed::PAUSED))->toBe([false, false])->and($isLogged(AiFailed::UNAVAILABLE))->toBe([true, true]);
});

it('writes to the super-admins once at 80% and once at the limit', function () {
    $suspended = User::factory()->create();
    app(GrantSuperAdmin::class)->handle($suspended);
    $suspended->delete();
    ($this->change)(['monthly_limit_micros' => 1_000_000]);
    ($this->spend)(797_000);
    FakeClaude::install()->says('1')->says('2')->says('3')->says('4');

    ($this->ask)();
    Notification::assertNothingSent();
    ($this->ask)();
    ($this->ask)();
    expect([($this->sent)(false), ($this->sent)(true)])->toBe([1, 0]);

    ($this->spend)(200_000);
    ($this->ask)();
    app(AiBudget::class)->watch();
    expect([($this->sent)(false), ($this->sent)(true)])->toBe([1, 1]);
    Notification::assertNotSentTo([$suspended, $this->user], AiLimitEmail::class);

    // A new month, a new count.
    $this->travelTo('2027-01-10 10:00:00');
    ($this->spend)(900_000, '2027-01-10 09:00:00');
    app(AiBudget::class)->watch();
    expect([($this->sent)(false), ($this->sent)(true)])->toBe([2, 1]);
});

it('writes again for a raised limit, and only about the limit when both are passed at once', function () {
    ($this->spend)(2_000_000);
    ($this->change)(['monthly_limit_micros' => 1_500_000]);
    expect([($this->sent)(false), ($this->sent)(true)])->toBe([0, 1]);

    Notification::assertSentTo($this->admin, AiLimitEmail::class, fn (AiLimitEmail $email, array $channels, User $to, ?string $locale) => str_ends_with($email->url, '/admin/ai') && $to->preferredLocale() === 'ar');

    // Lower says nothing new.
    ($this->change)(['monthly_limit_micros' => 1_000_000]);
    expect([($this->sent)(false), ($this->sent)(true)])->toBe([0, 1]);

    ($this->change)(['monthly_limit_micros' => 2_200_000]);
    expect([($this->sent)(false), ($this->sent)(true)])->toBe([1, 1])->and(($this->because)())->toBeNull();

    ($this->change)(['monthly_limit_micros' => null]);
    ($this->change)(['monthly_limit_micros' => 1_000_000]);
    expect([($this->sent)(false), ($this->sent)(true)])->toBe([1, 2]);
});

it('writes in the language of each of them', function () {
    foreach (['ar' => 'دولار', 'en' => '$48.13'] as $locale => $expected) {
        app()->setLocale($locale);
        $data = (new AiLimitEmail('https://x.test', false, 48_126_000, 60_000_000))->toMail($this->admin)->viewData;
        expect($data['intro'])->toContain($expected)->toContain('48.13')->toContain('60.00')->not->toContain(':');
    }
});

it('rounds as the panel does', function (int $micros, string $text) {
    app()->setLocale('en');
    expect((new AiLimitEmail('https://x.test', true, $micros, 10_000_000_000))->toMail($this->admin)->viewData['intro'])->toContain("\${$text} ")->toContain('$10,000.00');
})->with([[41_800_000, '41.80'], [1_234_567_890, '1,234.57'], [995_000, '1.00'], [804_999, '0.80'], [805_000, '0.81']]);

it('lets one of two calls at the same moment write', function () {
    DB::rollBack();
    try {
        $this->user = User::factory()->create();
        $this->admin = User::factory()->create();
        app(GrantSuperAdmin::class)->handle($this->admin);
        AiSettings::query()->create(['id' => 1, 'monthly_limit_micros' => 1_000_000]);
        ($this->spend)(850_000);
        // Another process that has marked the month and has not committed yet.
        $other = Process::env(['TEST_DB' => json_encode(config('database.connections.pgsql'))])->start([PHP_BINARY, '-r', <<<'PHP'
            $db = json_decode(getenv('TEST_DB'), true);
            $pdo = new PDO("pgsql:host={$db['host']};port={$db['port']};dbname={$db['database']}", $db['username'], $db['password']);
            $pdo->beginTransaction();
            $pdo->exec("update ai_settings set warned_for = '2026-12'");
            echo 'held';
            usleep(500_000);
            $pdo->commit();
            PHP]);
        $other->waitUntil(fn (string $type, string $output) => $output === 'held');

        app(AiBudget::class)->watch();

        expect($other->wait()->errorOutput())->toBe('')->and(($this->sent)(false))->toBe(0)
            ->and(AiSettings::current()->warned_for)->toBe('2026-12');
    } finally {
        DB::table('ai_settings')->delete();
        DB::table('admin_audit_log')->delete();
        DB::table('users')->whereIn('id', [$this->user->id, $this->admin->id])->delete();
    }
});
