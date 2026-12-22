<?php

use App\Modules\Entitlements\Models\UsageCounter;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Entitlements\Quota;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Carbon;

/** What a counter of the bound workspace holds. */
function used(string $metric, string $period): ?int
{
    return UsageCounter::query()->where('metric', $metric)->where('period', $period)->first()?->value;
}

it('counts usage up to the limit of the plan and refuses what would pass it', function () {
    Carbon::setTestNow('2027-01-15 10:00:00');
    $workspace = Tenants::workspace();
    Features::plan($workspace, limits: ['ai_credits' => 5]);

    Tenants::within($workspace, function () {
        $quota = app(Quota::class);
        $quota->consume('ai_credits');
        $quota->consume('ai_credits', 3);
        expect(used('ai_credits', '2027-01'))->toBe(4);

        // Two more would pass the limit: nothing is counted, not even the one that would still fit.
        try {
            $quota->consume('ai_credits', 2);
            $this->fail('The limit was passed.');
        } catch (ApiException $refused) {
            expect($refused->status)->toBe(429)
                ->and($refused->errorCode)->toBe('quota_exceeded')
                ->and($refused->details)->toBe(['metric' => 'ai_credits', 'resets_on' => '2027-02-01']);
        }
        expect(used('ai_credits', '2027-01'))->toBe(4);

        $quota->consume('ai_credits');
        expect(used('ai_credits', '2027-01'))->toBe(5)
            ->and(fn () => $quota->consume('ai_credits'))->toThrow(ApiException::class)
            ->and(UsageCounter::query()->count())->toBe(1);
    });
});

it('starts a monthly metric again in the next month, by the workspace\'s own calendar', function () {
    // 22:30 UTC on 31 January is already 1 February in Cairo, and still January in New York.
    Carbon::setTestNow('2027-01-31 22:30:00');
    $cairo = Tenants::workspace(null, ['timezone' => 'Africa/Cairo']);
    $newYork = Tenants::workspace(null, ['timezone' => 'America/New_York']);
    Features::plan($cairo, limits: ['ai_credits' => 1]);
    Features::plan($newYork, limits: ['ai_credits' => 1]);

    Tenants::within($cairo, function () {
        app(Quota::class)->consume('ai_credits');
        expect(used('ai_credits', '2027-02'))->toBe(1);
    });
    Tenants::within($newYork, function () {
        app(Quota::class)->consume('ai_credits');
        expect(used('ai_credits', '2027-01'))->toBe(1)
            ->and(fn () => app(Quota::class)->consume('ai_credits'))->toThrow(ApiException::class);
    });

    Carbon::setTestNow('2027-02-01 06:00:00');
    Tenants::within($newYork, function () {
        app(Quota::class)->consume('ai_credits');
        expect(used('ai_credits', '2027-02'))->toBe(1)->and(used('ai_credits', '2027-01'))->toBe(1);
    });
});

it('counts API requests per day', function () {
    Carbon::setTestNow('2027-03-10 12:00:00');
    $workspace = Tenants::workspace();
    Features::plan($workspace, limits: ['api_requests' => 2]);

    Tenants::within($workspace, function () {
        app(Quota::class)->consume('api_requests', 2);
        try {
            app(Quota::class)->consume('api_requests');
            $this->fail('The limit was passed.');
        } catch (ApiException $refused) {
            expect($refused->details)->toBe(['metric' => 'api_requests', 'resets_on' => '2027-03-11']);
        }
        expect(used('api_requests', '2027-03-10'))->toBe(2);
    });

    Carbon::setTestNow('2027-03-11 12:00:00');
    Tenants::within($workspace, fn () => app(Quota::class)->consume('api_requests'));
});

it('keeps storage as a running total that is given back when files go', function () {
    $workspace = Tenants::workspace();
    Features::plan($workspace, limits: ['storage_bytes' => 1000]);

    Tenants::within($workspace, function () {
        $quota = app(Quota::class);
        $quota->consume('storage_bytes', 800);
        try {
            $quota->consume('storage_bytes', 300);
            $this->fail('The limit was passed.');
        } catch (ApiException $refused) {
            expect($refused->details)->toBe(['metric' => 'storage_bytes', 'resets_on' => null]);
        }

        $quota->release('storage_bytes', 500);
        $quota->consume('storage_bytes', 300);
        expect(used('storage_bytes', 'total'))->toBe(600);

        // Never below zero, and releasing nothing or something that was never counted is harmless.
        $quota->release('storage_bytes', 5000);
        $quota->release('storage_bytes', 0);
        $quota->release('webhook_events');
        expect(used('storage_bytes', 'total'))->toBe(0);
    });
});

it('does not limit a metric the plan leaves out, and still counts it', function () {
    Carbon::setTestNow('2027-01-15 10:00:00');
    $workspace = Tenants::workspace();
    Features::plan($workspace, limits: ['ai_credits' => null]);

    Tenants::within($workspace, function () {
        app(Quota::class)->consume('ai_credits', 100000);
        app(Quota::class)->consume('webhook_events', 7);
        app(Quota::class)->ensureRoom('members', 1000000);

        expect(used('ai_credits', '2027-01'))->toBe(100000)->and(used('webhook_events', '2027-01'))->toBe(7);
    });
});

it('refuses odd amounts and metrics that are counted from their rows', function () {
    $workspace = Tenants::workspace();

    Tenants::within($workspace, function () {
        expect(fn () => app(Quota::class)->consume('ai_credits', -1))->toThrow(InvalidArgumentException::class)
            ->and(fn () => app(Quota::class)->consume('members'))->toThrow(InvalidArgumentException::class);
    });
});

it('keeps the usage of two workspaces apart', function () {
    Carbon::setTestNow('2027-01-15 10:00:00');
    $first = Tenants::workspace();
    $second = Tenants::workspace();
    Features::plan($first, limits: ['ai_credits' => 2]);
    Features::plan($second, limits: ['ai_credits' => 2]);

    Tenants::within($first, fn () => app(Quota::class)->consume('ai_credits', 2));
    Tenants::within($second, function () {
        expect(used('ai_credits', '2027-01'))->toBeNull();
        app(Quota::class)->consume('ai_credits', 2);
    });
    Tenants::within($first, fn () => expect(used('ai_credits', '2027-01'))->toBe(2));
});

it('limits the members of a workspace by its plan', function () {
    $workspace = Tenants::workspace();
    Features::plan($workspace, limits: ['members' => 2]);
    $client = Tenants::as($this, $workspace->owner, $workspace);
    $role = Role::system(Role::MEMBER)->id;

    $client->postJson('/api/v1/members/invite', ['email' => 'one@example.com', 'role_id' => $role])->assertCreated();
    $client->postJson('/api/v1/members/invite', ['email' => 'two@example.com', 'role_id' => $role])
        ->assertApiError(429, 'quota_exceeded')->assertContract()
        ->assertJsonPath('error.details', ['metric' => 'members', 'resets_on' => null]);
});

it('shows the usage against every limit of the plan', function () {
    Carbon::setTestNow('2027-01-15 10:00:00');
    $workspace = Tenants::workspace();
    Tenants::member($workspace, Role::MEMBER);
    Tenants::within($workspace, function () {
        app(Quota::class)->consume('ai_credits', 12);
        app(Quota::class)->consume('storage_bytes', 2048);
        app(Quota::class)->consume('api_requests', 3);
    });
    // Last month's usage is history.
    Carbon::setTestNow('2027-02-03 10:00:00');
    Tenants::within($workspace, fn () => app(Quota::class)->consume('ai_credits', 2));

    $response = Tenants::as($this, $workspace->owner, $workspace)->getJson('/api/v1/usage')->assertOk()->assertContract();

    expect($response->json('meta.plan.key'))->toBe('free')
        ->and(array_column($response->json('data'), null, 'metric'))->toBe([
            'ai_credits' => ['metric' => 'ai_credits', 'used' => 2, 'limit' => 100, 'period' => '2027-02', 'resets_on' => '2027-03-01'],
            'webhook_events' => ['metric' => 'webhook_events', 'used' => 0, 'limit' => 1000, 'period' => '2027-02', 'resets_on' => '2027-03-01'],
            'api_requests' => ['metric' => 'api_requests', 'used' => 0, 'limit' => 1000, 'period' => '2027-02-03', 'resets_on' => '2027-02-04'],
            'storage_bytes' => ['metric' => 'storage_bytes', 'used' => 2048, 'limit' => 1073741824, 'period' => null, 'resets_on' => null],
            'members' => ['metric' => 'members', 'used' => 2, 'limit' => 10, 'period' => null, 'resets_on' => null],
        ]);

    $viewer = Tenants::member($workspace, Role::VIEWER);
    Tenants::as($this, $viewer, $workspace)->getJson('/api/v1/usage')->assertOk();
});
