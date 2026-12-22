<?php

use App\Modules\Accounts\Support\AccountBalances;
use App\Modules\Accounts\Support\EntryAccounts;
use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// The safety net under the application scope: raw queries, as code that forgot the scope would make them.
beforeEach(function () {
    $this->first = Tenants::workspace();
    $this->second = Tenants::workspace();
    $this->account = Accounts::make($this->first);
    Accounts::make($this->second);
    RestrictedDatabaseRole::assume();
});

it('has row-level security forced', function () {
    $flags = DB::selectOne("select relrowsecurity, relforcerowsecurity from pg_class where relname = 'accounts'");

    expect($flags->relrowsecurity)->toBeTrue()->and($flags->relforcerowsecurity)->toBeTrue();
});

it('shows and changes only the rows of the bound workspace', function () {
    expect(DB::table('accounts')->count())->toBe(0);

    app(WorkspaceContext::class)->runAs($this->first, function () {
        expect(DB::table('accounts')->pluck('workspace_id')->all())->toBe([$this->first->id])
            ->and(DB::table('accounts')->where('workspace_id', $this->second->id)->update(['name' => 'X']))->toBe(0)
            ->and(DB::table('accounts')->where('workspace_id', $this->second->id)->delete())->toBe(0)
            ->and(fn () => DB::transaction(fn () => DB::table('accounts')->update(['workspace_id' => $this->second->id])))->toThrow(QueryException::class);

        $row = (array) DB::table('accounts')->first();
        expect(fn () => DB::transaction(fn () => DB::table('accounts')->insert([...$row, 'id' => Str::lower((string) Str::ulid()), 'workspace_id' => $this->second->id])))->toThrow(QueryException::class);
    });
});

it('keeps the shape of an account in the database too', function (array $change) {
    app(WorkspaceContext::class)->runAs($this->first, function () use ($change) {
        expect(fn () => DB::transaction(fn () => DB::table('accounts')->update($change)))->toThrow(QueryException::class, 'check');
    });
})->with([
    'private without an owner' => [['visibility' => 'private']],
    'a custody without a holder' => [['type' => 'custody']],
    'a credit card that opened with money' => [['type' => 'credit_card', 'opening_balance_amount' => 1]],
    'letters for digits' => [['last_four' => 'abcd']],
]);

it('works as the role the application has in production', function () {
    $client = Tenants::as($this, $this->first->owner, $this->first);
    $id = $client->postJson('/api/v1/accounts', ['type' => 'bank', 'name' => 'X', 'currency' => 'USD', 'visibility' => 'private'])->assertCreated()->json('data.id');
    $client->patchJson("/api/v1/accounts/{$id}", ['currency' => 'EUR', 'visibility' => 'workspace'])->assertOk();
    $client->getJson('/api/v1/accounts')->assertOk()->assertJsonCount(2, 'data');
    $client->postJson("/api/v1/accounts/{$id}/archive")->assertOk();
    $client->deleteJson("/api/v1/accounts/{$id}")->assertNoContent();

    Tenants::within($this->first, fn () => DB::transaction(function () {
        $account = app(EntryAccounts::class)->one($this->account->id);
        expect(app(AccountBalances::class)->move($account->id, Money::of(5, $account->currency))->current_balance->amount)->toBe(5);
    }), as: $this->first->owner);
});
