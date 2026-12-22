<?php

use App\Modules\Accounts\Support\AccountBalances;
use App\Modules\Accounts\Support\AccountUsage;
use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    $this->client = fn () => Tenants::as($this, $this->workspace->owner, $this->workspace);
    [$this->used, $this->free] = [Accounts::make($this->workspace), Accounts::make($this->workspace)];
});

it('asks the modules whether an account is in use before it is deleted or changes its currency', function () {
    $asked = [];
    app(AccountUsage::class)->register('fake_ledger', function (string $id) use (&$asked): bool {
        $asked[] = [$id, app(WorkspaceContext::class)->id(), DB::transactionLevel() > 1];

        return $id === $this->used->id;
    });
    app(AccountUsage::class)->register('fake_goals', fn (string $id): bool => false);

    ($this->client)()->deleteJson("/api/v1/accounts/{$this->used->id}")->assertApiError(409, 'account_in_use')->assertContract();
    ($this->client)()->patchJson("/api/v1/accounts/{$this->used->id}", ['currency' => 'USD'])->assertApiError(409, 'account_in_use')->assertContract();
    expect($asked)->toBe(array_fill(0, 2, [$this->used->id, $this->workspace->id, true]));

    // Everything else still works.
    ($this->client)()->patchJson("/api/v1/accounts/{$this->used->id}", ['name' => 'X', 'currency' => 'EGP', 'opening_balance' => ['amount' => 5, 'currency' => 'EGP']])->assertOk();
    ($this->client)()->postJson("/api/v1/accounts/{$this->used->id}/archive")->assertOk();
    ($this->client)()->patchJson("/api/v1/accounts/{$this->free->id}", ['currency' => 'USD'])->assertOk();
    ($this->client)()->deleteJson("/api/v1/accounts/{$this->free->id}")->assertNoContent();
});

it('counts an account whose balance moved as used, whoever forgot to register', function () {
    Tenants::within($this->workspace, fn () => DB::transaction(fn () => app(AccountBalances::class)->move($this->used->id, Money::of(5, 'EGP'))));

    ($this->client)()->deleteJson("/api/v1/accounts/{$this->used->id}")->assertApiError(409, 'account_in_use');
    ($this->client)()->patchJson("/api/v1/accounts/{$this->used->id}", ['currency' => 'USD'])->assertApiError(409, 'account_in_use');
});
