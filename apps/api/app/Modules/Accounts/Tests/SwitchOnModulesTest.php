<?php

use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Entitlements\Models\WorkspaceModule;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Entitlements\ModuleGate;
use App\Modules\Kernel\Modules\Manifest;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\Exceptions;

beforeEach(function () {
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    $this->post = fn (array $data, $user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace)
        ->postJson('/api/v1/accounts', ['type' => 'cash', 'name' => 'X', 'currency' => 'EGP', ...$data])->assertCreated()->assertContract()->json('meta.modules_enabled');
    $this->isOn = fn (): bool => Tenants::within($this->workspace, fn () => app(ModuleGate::class)->enabled('multi_currency'));
});

it('switches multi_currency on for the first account in another currency', function () {
    // Whoever creates it: a plain member may not switch modules themselves.
    $member = Tenants::member($this->workspace);

    expect(($this->post)([], $member))->toBe([])->and(($this->isOn)())->toBeFalse()
        ->and(($this->post)(['currency' => 'USD'], $member))->toBe(['multi_currency'])->and(($this->isOn)())->toBeTrue()
        ->and(($this->post)(['currency' => 'EUR'], $member))->toBe([]);
});

it('leaves it off when somebody switched it off before', function () {
    ($this->post)(['currency' => 'USD']);
    Features::disable($this->workspace, 'multi_currency');

    expect(($this->post)(['currency' => 'USD']))->toBe([])->and(($this->isOn)())->toBeFalse();
});

it('does not tell the others about a private account by switching something on', function () {
    expect(($this->post)(['currency' => 'USD', 'visibility' => 'private']))->toBe([])->and(($this->isOn)())->toBeFalse();
});

it('says the type of the account too', function () {
    Features::register(...array_map(
        fn (string $key, string $trigger) => Manifest::fromArray(['key' => $key, 'auto_enable_on' => [$trigger]], __DIR__, 'Fixtures'),
        ['fx_cards', 'fx_foreign_banks', 'fx_base_banks'],
        ['account.created:type=credit_card', 'account.created:type=bank,currency=foreign', 'account.created:type=bank,currency=base'],
    ));

    expect(($this->post)(['type' => 'credit_card']))->toEqualCanonicalizing(['credit_cards', 'fx_cards'])
        ->and(($this->post)(['type' => 'bank']))->toBe(['fx_base_banks'])
        ->and(($this->post)(['type' => 'bank', 'currency' => 'USD']))->toEqualCanonicalizing(['multi_currency', 'fx_foreign_banks']);
});

it('keeps the account when switching on fails, and does not make the client send it again', function () {
    Exceptions::fake();
    // Any failure after the account is stored will do.
    WorkspaceModule::creating(fn () => throw new RuntimeException('no'));

    expect(($this->post)(['currency' => 'USD']))->toBe([])->and(($this->isOn)())->toBeFalse()
        ->and(Tenants::within($this->workspace, fn () => Account::query()->count()))->toBe(1);
    Exceptions::assertReported(RuntimeException::class);
});

it('switches nothing on by itself in the Action, which may run inside a transaction', function () {
    Accounts::make($this->workspace, ['currency' => 'USD']);

    expect(($this->isOn)())->toBeFalse();
});
