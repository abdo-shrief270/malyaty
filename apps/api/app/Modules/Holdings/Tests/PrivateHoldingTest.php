<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Holdings\Testing\Metals;
use App\Modules\Tenancy\Testing\Tenants;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/../../Reports/Tests/Helpers.php';

// Karim has gold, a certificate and an account that only he sees.
beforeEach(function () {
    $this->travelTo('2026-10-15 09:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($this->workspace, 'holdings', 'scheduled');
    Metals::own($this->workspace, '2026-10-15', 620000);
    $this->karim = Tenants::member($this->workspace, 'admin');
    $this->karim->forceFill(['name' => 'Karim Nobody Names'])->save();
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
    Accounts::make($this->workspace, ['opening_on' => '2025-01-01'], 100000);
    $this->safe = Accounts::make($this->workspace, ['name' => 'Hidden safe', 'visibility' => 'private', 'opening_on' => '2024-01-01'], 7777777, $this->karim);
    $this->gold = holdingOf($this->workspace, ['type' => 'gold', 'name' => 'Secret ring', 'visibility' => 'private', 'purchased_on' => '2025-02-02'], $this->karim);
    $this->certificate = ($this->client)($this->karim)->postJson('/api/v1/holdings', [
        'type' => 'certificate', 'name' => 'Secret certificate', 'visibility' => 'private', 'purchase_amount' => money(5555555), 'return_rate' => '18', 'payout_frequency' => 'monthly',
        'matures_on' => '2028-01-20', 'payout_account_id' => $this->safe->id,
    ])->assertCreated()->assertJsonPath('data.payout.status', 'planned')->json('data');
    $this->car = holdingOf($this->workspace);
});

/** Everything somebody else reads, by path. */
function readAround($client, array $paths): array
{
    return array_combine($paths, array_map(fn (string $path) => $client()->getJson("/api/v1/{$path}")->assertOk()->getContent(), $paths));
}

it('shows nobody else anything of it', function () {
    foreach ([$this->workspace->owner, Tenants::member($this->workspace), Tenants::member($this->workspace, 'viewer')] as $user) {
        $client = fn () => ($this->client)($user);
        $bodies = readAround($client, ['holdings', 'holdings?filter[is_archived]=true', 'net-worth', 'net-worth/history', 'dashboard?keys=net_worth,upcoming', 'scheduled-items', 'accounts', ...$user->is($this->workspace->owner) ? ['activity?limit=100'] : []]);
        foreach ($bodies as $body) {
            foreach (['Secret', 'Hidden safe', $this->gold->id, $this->certificate['id'], $this->safe->id, '24800000', '5555555', '7777777', $this->certificate['payout']['scheduled_item_id']] as $secret) {
                expect($body)->not->toContain($secret);
            }
        }
        expect(json_decode($bodies['net-worth'], true)['data'])->toMatchArray(['net' => money(200000), 'liabilities' => money(0)])
            // Not even that somebody has been here for longer.
            ->and(json_decode($bodies['net-worth/history'], true)['data'])->toHaveCount(13);
        $missing = $client()->getJson('/api/v1/holdings/01jaaaaaaaaaaaaaaaaaaaaaaa')->assertNotFound()->getContent();
        foreach ([$this->gold->id, $this->certificate['id']] as $id) {
            expect($client()->getJson("/api/v1/holdings/{$id}")->assertNotFound()->getContent())->toBe($missing);
            $client()->getJson("/api/v1/holdings/{$id}/valuations")->assertNotFound();
            $client()->patchJson("/api/v1/holdings/{$id}", ['visibility' => 'workspace'])->assertNotFound();
            $client()->deleteJson("/api/v1/holdings/{$id}")->assertNotFound();
            $client()->postJson("/api/v1/holdings/{$id}/valuations", ['amount' => money(1)])->assertNotFound();
        }
    }
    expect(($this->client)()->getJson('/api/v1/activity?limit=100')->getContent())->not->toContain($this->karim->id)->not->toContain('Karim Nobody Names');
});

it('shows its owner the shared part and their own', function () {
    $is = ($this->client)($this->karim)->getJson('/api/v1/net-worth')->assertOk()->json('data');
    expect($is['net'])->toBe(money(200000 + 7777777 + 24800000 + 5555555))->and(array_column($is['owns'], 'kind'))->toBe(['gold', 'accounts', 'certificate', 'vehicle']);
    ($this->client)($this->karim)->getJson('/api/v1/net-worth/history?months=60')->assertOk()->assertJsonPath('data.0.net', money(7777777 + 5555555 + 100000));
    expect(widgetFor($this, $this->workspace, $this->karim, 'net_worth')['net'])->toBe($is['net']);
    ($this->client)($this->karim)->getJson('/api/v1/holdings')->assertOk()->assertJsonCount(3, 'data');
});

it('leaves the sums of the others when it is hidden, and comes into them when it is shared', function () {
    $net = fn () => ($this->client)()->getJson('/api/v1/net-worth')->json('data.net.amount');
    $patch = fn (string $id, array $data, $user = null) => ($this->client)($user)->patchJson("/api/v1/holdings/{$id}", $data);
    // What it was called while it was hidden stays hidden in the log.
    $patch($this->gold->id, ['visibility' => 'workspace', 'name' => 'Ring'], $this->karim)->assertOk()->assertContract()->assertJsonPath('data.visibility', 'workspace');
    expect($net())->toBe(200000 + 24800000)->and(($this->client)()->getJson('/api/v1/activity?limit=100')->getContent())->toContain('holding.visibility_changed')->not->toContain('Secret');
    // A manager does not hide it from everybody, only who added it.
    $patch($this->gold->id, ['visibility' => 'private'])->assertForbidden()->assertContract();
    $patch($this->gold->id, ['name' => 'Our ring'])->assertOk();
    $patch($this->gold->id, ['visibility' => 'private', 'name' => 'Mine again'], $this->karim)->assertOk();
    expect($net())->toBe(200000)->and(($this->client)()->getJson('/api/v1/activity?limit=100')->getContent())->not->toContain('Mine again');
});
