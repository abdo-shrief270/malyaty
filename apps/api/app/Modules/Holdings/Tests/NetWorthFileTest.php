<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Reports\Models\ReportExport;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/../../Reports/Tests/Helpers.php';

// Net worth as a file (WP-304): who sees what in it, and for how long it is theirs.

beforeEach(function () {
    Storage::fake('local');
    Carbon::setTestNow('2026-03-15 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($this->workspace, 'holdings');
    Features::enable($this->workspace, 'scheduled');
    $this->owner = $this->workspace->owner;
    $this->member = Tenants::member($this->workspace);
    $this->as = fn ($user) => Tenants::as($this, $user, $this->workspace);
    $this->question = ['report' => 'net_worth', 'months' => 1, 'format' => 'csv'];
    $this->ask = fn ($user): string => ($this->as)($user)->postJson('/api/v1/reports/export', $this->question)->assertStatus(202)->json('data.id');
    $this->role = fn (array $permissions) => Tenants::within($this->workspace, fn () => WorkspaceMember::query()->where('user_id', $this->member->id)
        ->update(['role_id' => Tenants::role($this->workspace, 'Role '.count($permissions).implode(' ', $permissions), $permissions)->id]));
    $this->today = fn ($user): string => last(explode("\n", trim(reportFileFor($this, $this->workspace, $user, $this->question))));
});

it('has nothing private of somebody else in it', function () {
    Accounts::make($this->workspace, ['name' => 'Bank', 'opening_on' => '2026-01-01'], 100000);
    Accounts::make($this->workspace, ['name' => 'Hidden', 'visibility' => 'private', 'opening_on' => '2026-01-01'], 7000000, as: $this->owner);
    holdingOf($this->workspace, ['name' => 'Hidden flat', 'visibility' => 'private']);
    holdingOf($this->workspace, ['name' => 'Car']);
    expect(($this->today)($this->member))->toBe('2026-03-15,2000.00,0.00,2000.00')
        ->and(($this->today)($this->owner))->toBe('2026-03-15,73000.00,0.00,73000.00');

    // Nor its name, where gold has no price.
    holdingOf($this->workspace, ['type' => 'gold', 'name' => 'Hidden ring', 'visibility' => 'private']);
    holdingOf($this->workspace, ['type' => 'gold', 'name' => 'Coins']);
    expect(reportFileFor($this, $this->workspace, $this->member, $this->question))->toContain('Coins')->not->toContain('Hidden')
        ->and(reportFileFor($this, $this->workspace, $this->owner, $this->question))->toContain('Hidden ring');
});

it('is taken back from the others when a holding turns private', function () {
    $car = holdingOf($this->workspace);
    [$theirs, $own] = [($this->ask)($this->member), ($this->ask)($this->owner)];
    $custom = ($this->as)($this->member)->postJson('/api/v1/reports/export', ['report' => 'custom', 'format' => 'csv', 'show' => 'spending', 'by' => 'month', 'from' => '2026-01-01', 'to' => '2026-12-31'])->json('data.id');
    changeHolding($this->workspace, $car, ['name' => 'Old car']);
    ($this->as)($this->member)->getJson("/api/v1/exports/{$theirs}/download")->assertOk();

    changeHolding($this->workspace, $car, ['visibility' => 'private']);
    ($this->as)($this->member)->getJson("/api/v1/exports/{$theirs}")->assertJsonPath('data.status', 'failed');
    ($this->as)($this->member)->getJson("/api/v1/exports/{$theirs}/download")->assertApiError(409, 'export_not_ready');
    // A report of transactions has no holdings in it.
    ($this->as)($this->member)->getJson("/api/v1/exports/{$custom}/download")->assertOk();
    ($this->as)($this->owner)->getJson("/api/v1/exports/{$own}/download")->assertOk();
    expect(Storage::disk('local')->allFiles())->toHaveCount(2)->and(Tenants::within($this->workspace, fn () => ReportExport::query()->count()))->toBe(3);
});

it('is not given away when a part of it is theirs to see no more', function () {
    $all = ['reports.view', 'holdings.view', 'accounts.view', 'dues.view', 'scheduled.view', 'credit_cards.view'];
    $download = fn (string $id) => ($this->as)($this->member)->getJson("/api/v1/exports/{$id}/download");
    ($this->role)($all);
    $id = ($this->ask)($this->member);
    $download($id)->assertOk();
    foreach (['accounts.view', 'dues.view', 'scheduled.view'] as $gone) {
        ($this->role)(array_values(array_diff($all, [$gone])));
        $download($id)->assertApiError(403, 'forbidden');
        // What is made now is without it, and theirs.
        $without = ($this->ask)($this->member);
        $download($without)->assertOk();
        ($this->role)($all);
        $download($without)->assertOk();
        $download($id)->assertOk();
    }
    // The days to pay of a card are on the page and not in the file.
    ($this->role)(array_values(array_diff($all, ['credit_cards.view'])));
    $download($id)->assertOk();
    // Switched off, and then the right as well.
    Features::disable($this->workspace, 'planning', 'forecast', 'calendar', 'scheduled');
    ($this->role)(array_values(array_diff($all, ['scheduled.view'])));
    $download($id)->assertApiError(403, 'forbidden');
});
