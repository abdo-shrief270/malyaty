<?php

use App\Modules\Entitlements\Actions\AutoEnableModules;
use App\Modules\Entitlements\Actions\SwitchModule;
use App\Modules\Entitlements\Models\WorkspaceModule;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Kernel\Modules\Manifest;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    registerFixtureModules();
    $manifest = fn (string $key, array $triggers, array $more = []): Manifest => Manifest::fromArray(['key' => $key, 'auto_enable_on' => $triggers, ...$more], __DIR__, 'App\\Modules\\Entitlements\\Tests');
    Features::register(
        $manifest('fx_cards', ['thing.created:type=card'], ['requires' => ['fx_ledger']]),
        $manifest('fx_abroad', ['thing.created:type=card,currency=foreign', 'other.created']),
        $manifest('fx_office', ['thing.created:type=card'], ['workspace_types' => ['business']]),
    );
});

/** @return list<string> */
function thingCreated(Workspace $workspace, string $event, array $attributes = [], mixed $user = null): array
{
    return Tenants::within($workspace, fn () => app(AutoEnableModules::class)->handle($event, $attributes), $user ?? $workspace->owner);
}

it('switches on what the event calls for, with what that requires, and nothing else', function () {
    $workspace = Tenants::workspace();

    expect(thingCreated($workspace, 'thing.created', ['type' => 'cash']))->toBe([])
        ->and(thingCreated($workspace, 'thing.removed', ['type' => 'card']))->toBe([])
        ->and(thingCreated($workspace, 'thing.created', ['type' => 'card', 'currency' => 'base']))->toBe(['fx_ledger', 'fx_cards'])
        ->and(thingCreated($workspace, 'thing.created', ['type' => 'card', 'currency' => 'foreign']))->toBe(['fx_abroad'])
        ->and(thingCreated($workspace, 'other.created'))->toBe([]);

    Tenants::within($workspace, function () {
        expect(WorkspaceModule::query()->pluck('enabled_via')->unique()->all())->toBe(['auto'])
            ->and(ActivityLog::query()->where('action', 'module.enabled')->count())->toBe(3);
    });
});

it('works for a member who may not switch modules', function () {
    $workspace = Tenants::workspace();
    $member = Tenants::member($workspace, 'member');

    expect(thingCreated($workspace, 'other.created', user: $member))->toBe(['fx_abroad']);
});

it('leaves a module alone that this workspace switched off, or whose requirement it switched off', function () {
    $workspace = Tenants::workspace();
    Features::enable($workspace, 'fx_abroad', 'fx_ledger');
    Features::disable($workspace, 'fx_abroad', 'fx_ledger');

    expect(thingCreated($workspace, 'thing.created', ['type' => 'card', 'currency' => 'foreign']))->toBe([]);

    // Asked again in the switch itself: the module may have been switched off after AutoEnableModules looked.
    $switch = fn (string $key, string $via): array => Tenants::within($workspace, fn () => app(SwitchModule::class)->enable($key, $via), $workspace->owner);
    expect($switch('fx_abroad', 'auto'))->toBe([])
        ->and($switch('fx_cards', 'auto'))->toBe([])
        ->and($switch('fx_abroad', 'manual'))->toBe(['fx_abroad']);
});

it('skips what the plan or the type of workspace does not have, without an error', function () {
    $workspace = Tenants::workspace();
    Features::plan($workspace, ['fx_ledger', 'fx_office']);

    expect(thingCreated($workspace, 'thing.created', ['type' => 'card', 'currency' => 'foreign']))->toBe([]);
});
