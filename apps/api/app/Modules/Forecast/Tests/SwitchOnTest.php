<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Entitlements\Support\WorkspaceEntitlements;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Helpers.php';

// A workspace from before these modules: it has what repeats, and none of them.
beforeEach(function () {
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    DB::table('workspace_modules')->whereIn('module_key', ['forecast', 'calendar', 'planning'])->delete();
    app()->forgetInstance(WorkspaceEntitlements::class);
    $this->account = Accounts::make($this->workspace);
    $this->on = fn () => DB::table('workspace_modules')->where('workspace_id', $this->workspace->id)->where('enabled', true)->whereIn('module_key', ['forecast', 'calendar', 'planning'])->pluck('module_key')->sort()->values()->all();
    $this->create = fn ($user = null, $account = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace)->withHeader('Idempotency-Key', uniqid())
        ->postJson('/api/v1/scheduled-items', repeating($account ?? $this->account, ['schedule' => ['frequency' => 'monthly', 'starts_on' => now()->addDays(3)->toDateString()]]))->assertCreated()->assertContract();
});

it('comes with the first shared item, whoever makes it', function () {
    $member = Tenants::member($this->workspace);
    ($this->create)($member);
    expect(($this->on)())->toBe(['calendar', 'forecast', 'planning']);

    // Not again when somebody has switched one off.
    Features::disable($this->workspace, 'planning');
    ($this->create)();
    expect(($this->on)())->toBe(['calendar', 'forecast']);
});

it('tells nobody that a member has something private', function () {
    $mona = Tenants::member($this->workspace);
    $secret = Accounts::make($this->workspace, ['visibility' => 'private'], as: $mona);
    $read = fn () => Tenants::as($this, $this->workspace->owner, $this->workspace)->getJson('/api/v1/activity?limit=100')->assertOk()->json('data');
    $before = $read();
    ($this->create)($mona, $secret);
    expect(($this->on)())->toBe([])->and($read())->toBe($before);
});

it('does nothing for an item that is rolled back', function () {
    DB::beginTransaction();
    monthly($this->workspace, $this->account, 'Rent', 100, now()->addDays(3)->toDateString());
    DB::rollBack();
    expect(($this->on)())->toBe([]);
    DB::transaction(function () {
        monthly($this->workspace, $this->account, 'Rent', 100, now()->addDays(3)->toDateString());
        expect(($this->on)())->toBe([]);
    });
});
