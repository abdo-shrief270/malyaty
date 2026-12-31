<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Contacts\Actions\CreateDue;
use App\Modules\Contacts\Actions\RecordDuePayment;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Helpers.php';

// The safety net under the application scope: raw queries, as code that forgot the scope would make them.
beforeEach(function () {
    $this->first = Tenants::workspace();
    $this->second = Tenants::workspace();
    foreach ([$this->first, $this->second] as $workspace) {
        $contact = contactOf($workspace);
        $due = Tenants::within($workspace, fn () => app(CreateDue::class)->handle(dueData($contact, data: ['amount' => Money::of(100, 'EGP')])), as: $workspace->owner);
        // A draft: a payment that is none yet.
        $account = Accounts::make($workspace, ['currency' => 'EGP']);
        Tenants::within($workspace, fn () => app(RecordDuePayment::class)->handle($due, ['account_id' => $account->id, 'status' => 'draft']), as: $workspace->owner);
    }
    $this->context = app(WorkspaceContext::class);
    RestrictedDatabaseRole::assume();
});

/** What a row can be inserted with again: not the generated column. */
function insertable(string $table): array
{
    return Arr::except((array) DB::table($table)->first(), ['due_sort']);
}

it('has row-level security forced on every table', function (string $table) {
    $flags = DB::selectOne('select relrowsecurity, relforcerowsecurity from pg_class where relname = ?', [$table]);

    expect($flags->relrowsecurity)->toBeTrue()->and($flags->relforcerowsecurity)->toBeTrue();
})->with(['contacts', 'dues', 'due_payments']);

it('shows and changes only the rows of the bound workspace', function (string $table) {
    expect(DB::table($table)->count())->toBe(0);

    $this->context->runAs($this->first, function () use ($table) {
        $violates = fn (QueryException $e) => expect($e->getCode())->toBe('42501');
        expect(DB::table($table)->pluck('workspace_id')->unique()->values()->all())->toBe([$this->first->id])
            ->and(DB::table($table)->where('workspace_id', $this->second->id)->update(['updated_at' => now()]))->toBe(0)
            ->and(DB::table($table)->where('workspace_id', $this->second->id)->delete())->toBe(0)
            ->and(fn () => DB::transaction(fn () => DB::table($table)->update(['workspace_id' => $this->second->id])))->toThrow($violates)
            ->and(fn () => DB::transaction(fn () => DB::table($table)->insert([...insertable($table), 'id' => Str::lower((string) Str::ulid()), 'workspace_id' => $this->second->id])))->toThrow($violates);
    });
})->with(['contacts', 'dues', 'due_payments']);

it('does not owe anything to a contact of another workspace, whatever the code says', function () {
    $theirs = $this->context->runAs($this->second, fn () => DB::table('contacts')->value('id'));

    $this->context->runAs($this->first, fn () => expect(fn () => DB::transaction(fn () => DB::table('dues')->update(['contact_id' => $theirs])))
        ->toThrow(fn (QueryException $e) => expect($e->getCode())->toBe('23503')));
});

it('ties no payment to a due or a transaction of another workspace, and none twice', function () {
    [$due, $transaction] = $this->context->runAs($this->second, fn () => [DB::table('dues')->value('id'), DB::table('transactions')->value('id')]);

    $this->context->runAs($this->first, function () use ($due, $transaction) {
        $insert = fn (array $change) => fn () => DB::transaction(fn () => DB::table('due_payments')->insert([...insertable('due_payments'), 'id' => Str::lower((string) Str::ulid()), ...$change]));
        foreach ([[['due_id' => $due], '23503'], [['transaction_id' => $transaction], '23503'], [[], '23505']] as [$change, $code]) {
            expect($insert($change))->toThrow(fn (QueryException $e) => expect($e->getCode())->toBe($code));
        }
        expect(fn () => DB::transaction(fn () => DB::table('due_payments')->update(['amount' => 0])))->toThrow(fn (QueryException $e) => expect($e->getCode())->toBe('23514'));
    });
});

it('keeps status and amounts together, whatever the code says', function (array $change) {
    $this->context->runAs($this->first, fn () => expect(fn () => DB::transaction(fn () => DB::table('dues')->update($change)))
        ->toThrow(fn (QueryException $e) => expect($e->getCode())->toBe('23514')));
})->with([
    'more settled than owed' => [['settled_amount' => 101, 'status' => 'settled']],
    'less than nothing' => [['settled_amount' => -1]],
    'settled without a payment' => [['status' => 'settled']],
    'cancelled with one' => [['settled_amount' => 1, 'status' => 'cancelled']],
    'still open' => [['settled_amount' => 1]],
    'nothing owed' => [['amount' => 0]],
    'half an origin' => [['origin_type' => 'invoice']],
]);

it('works as the role the application has in production', function () {
    $client = Tenants::as($this, $this->first->owner, $this->first);
    $contact = $client->postJson('/api/v1/contacts', ['name' => 'Mona', 'is_client' => true])->assertCreated()->json('data.id');
    $due = $client->postJson('/api/v1/dues', dueData($contact))->assertCreated()->json('data.id');
    $account = $client->postJson('/api/v1/accounts', ['type' => 'cash', 'name' => 'X', 'currency' => 'EGP'])->assertCreated()->json('data.id');
    $paid = $client->postJson("/api/v1/dues/{$due}/settle", ['account_id' => $account])->assertCreated()->assertJsonPath('data.status', 'settled')->json('data.payments.0');
    $client->deleteJson("/api/v1/dues/{$due}/payments/{$paid['id']}")->assertNoContent();
    $client->postJson("/api/v1/dues/{$due}/settle", ['transaction_id' => $paid['transaction_id'], 'amount' => ['amount' => 1, 'currency' => 'EGP']])->assertCreated();
    $client->postJson("/api/v1/transactions/{$paid['transaction_id']}/void", ['reason' => 'x'])->assertOk();
    $client->patchJson("/api/v1/dues/{$due}", ['is_cancelled' => true])->assertOk();
    $client->getJson("/api/v1/contacts/{$contact}/balance")->assertOk();
    $client->deleteJson("/api/v1/dues/{$due}")->assertNoContent();
    // Its transaction is there for good.
    $client->deleteJson("/api/v1/contacts/{$contact}")->assertApiError(409, 'contact_in_use');
    expect($client->getJson('/api/v1/contacts')->assertOk()->json('data'))->toHaveCount(2)
        ->and($client->getJson('/api/v1/dues')->assertOk()->json('data'))->toHaveCount(1);
});
