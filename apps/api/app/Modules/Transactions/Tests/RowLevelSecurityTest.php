<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Actions\SaveTemplate;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Helpers.php';

// The safety net under the application scope: raw queries, as code that forgot the scope would make them.
beforeEach(function () {
    $this->first = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    $this->second = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    foreach ([$this->first, $this->second] as $workspace) {
        Transactions::expense($workspace, Accounts::make($workspace), data: ['contact_id' => contactOf($workspace)->id]);
        Tenants::within($workspace, fn () => app(SaveTemplate::class)->handle(null, ['name' => 'x', 'payload' => ['type' => 'income']]), as: $workspace->owner);
    }
    $this->context = app(WorkspaceContext::class);
    $this->fails = fn (string $state, Closure $statement) => expect(fn () => DB::transaction($statement))->toThrow(fn (QueryException $e) => expect($e->getCode())->toBe($state));
    RestrictedDatabaseRole::assume();
});

it('has row-level security forced on every table', function (string $table) {
    $flags = DB::selectOne('select relrowsecurity, relforcerowsecurity from pg_class where relname = ?', [$table]);

    expect($flags->relrowsecurity)->toBeTrue()->and($flags->relforcerowsecurity)->toBeTrue();
})->with(['transactions', 'transaction_lines', 'transaction_templates']);

it('shows and changes only the rows of the bound workspace', function (string $table) {
    expect(DB::table($table)->count())->toBe(0);

    $this->context->runAs($this->first, function () use ($table) {
        expect(DB::table($table)->pluck('workspace_id')->unique()->values()->all())->toBe([$this->first->id])
            ->and(DB::table($table)->where('workspace_id', $this->second->id)->update(['updated_at' => now()]))->toBe(0)
            ->and(DB::table($table)->where('workspace_id', $this->second->id)->delete())->toBe(0);
        ($this->fails)('42501', fn () => DB::table($table)->update(['workspace_id' => $this->second->id]));
        ($this->fails)('42501', fn () => DB::table($table)->insert([...(array) DB::table($table)->first(), 'id' => Str::lower((string) Str::ulid()), 'workspace_id' => $this->second->id]));
    });
})->with(['transactions', 'transaction_lines', 'transaction_templates']);

it('is on nothing of another workspace, whatever the code says', function () {
    $theirs = $this->context->runAs($this->second, fn () => DB::table('transactions')->first());

    $this->context->runAs($this->first, function () use ($theirs) {
        ($this->fails)('23503', fn () => DB::table('transactions')->update(['account_id' => $theirs->account_id]));
        ($this->fails)('23503', fn () => DB::table('transactions')->update(['contact_id' => $theirs->contact_id]));
        ($this->fails)('23503', fn () => DB::table('transaction_lines')->update(['transaction_id' => $theirs->id]));
    });
});

it('keeps what belongs together together, whatever the code says', function (array $change, string $state = '23514') {
    $this->context->runAs($this->first, fn () => ($this->fails)($state, fn () => DB::table('transactions')->update($change)));
})->with([
    'nothing' => [['amount' => 0]],
    'an expense that comes in' => [['direction' => 'in']],
    'a direction' => [['direction' => 'up']],
    'a status' => [['status' => 'gone']],
    'a transfer alone' => [['type' => 'transfer']],
    'half a typed rate' => [['fx_typed' => '1.5']],
    'a private one of nobody' => [['visibility' => 'private']],
    'a void without a reason' => [['status' => 'void', 'voided_at' => '2026-01-01']],
    'a reason without a void' => [['void_reason' => 'x']],
    'a deleted one that was posted' => [['deleted_at' => '2026-01-01']],
    'another currency than the account' => [['currency' => 'USD'], '23503'],
]);

it('works as the role the application has in production', function () {
    $client = Tenants::as($this, $this->first->owner, $this->first);
    $account = $client->postJson('/api/v1/accounts', ['type' => 'cash', 'name' => 'A', 'currency' => 'EGP'])->assertCreated()->json('data.id');
    $other = $client->postJson('/api/v1/accounts', ['type' => 'cash', 'name' => 'B', 'currency' => 'EGP'])->assertCreated()->json('data.id');
    $id = $client->postJson('/api/v1/transactions', ['type' => 'income', 'account_id' => $account, 'amount' => money(100), 'status' => 'draft'])->assertCreated()->json('data.id');
    $client->patchJson("/api/v1/transactions/{$id}", ['amount' => money(200), 'lines' => [['amount' => money(150)], ['amount' => money(50)]]])->assertOk();
    $client->postJson("/api/v1/transactions/{$id}/post")->assertOk();
    $client->postJson('/api/v1/transactions/transfer', ['from_account_id' => $account, 'to_account_id' => $other, 'amount' => money(50)])->assertCreated();
    $client->patchJson("/api/v1/accounts/{$other}", ['visibility' => 'private'])->assertOk();
    $client->postJson("/api/v1/transactions/{$id}/void", ['reason' => 'x'])->assertOk();
    $draft = $client->postJson('/api/v1/transactions', ['type' => 'income', 'account_id' => $account, 'amount' => money(100), 'status' => 'draft'])->json('data.id');
    $client->deleteJson("/api/v1/transactions/{$draft}")->assertNoContent();
    expect($client->getJson('/api/v1/transactions')->assertOk()->json('data'))->toHaveCount(3)
        ->and($client->getJson("/api/v1/accounts/{$account}")->json('data.current_balance.amount'))->toBe(-50);
});
