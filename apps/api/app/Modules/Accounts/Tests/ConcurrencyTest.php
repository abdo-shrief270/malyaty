<?php

use App\Modules\Accounts\Actions\ArchiveAccount;
use App\Modules\Accounts\Actions\CreateAccount;
use App\Modules\Accounts\Actions\DeleteAccount;
use App\Modules\Accounts\Actions\UpdateAccount;
use App\Modules\Accounts\Events\AccountVisibilityChanged;
use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Support\AccountBalances;
use App\Modules\Accounts\Support\EntryAccounts;
use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;

// Two real connections. A second one sees only what is committed, so these tests leave the transaction of the test
// and clean up themselves.
beforeEach(function () {
    DB::rollBack();
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    $this->in = fn (Closure $callback) => Tenants::within($this->workspace, $callback, as: $this->workspace->owner);
    $this->account = Accounts::make($this->workspace, openingBalance: 1000);
    $this->balance = fn (?Account $of = null): int => ($this->in)(fn () => Account::query()->findOrFail(($of ?? $this->account)->id)->current_balance->amount);
    $this->move = fn (int $amount) => fn () => ($this->in)(fn () => DB::transaction(fn () => app(AccountBalances::class)->move($this->account->id, Money::of($amount, 'EGP'))));
    $this->waits = fn (QueryException $e) => expect($e->getCode())->toBe('55P03');
    // The callback on the second connection.
    config(['database.connections.second' => config('database.connections.pgsql')]);
    $this->second = function (Closure $callback) {
        DB::setDefaultConnection('second');
        try {
            return $callback();
        } finally {
            DB::setDefaultConnection('pgsql');
        }
    };
    // Another process that runs statements in a transaction with a pause after each, says "1", "2"... as they are done,
    // and commits.
    $this->meanwhile = function (array $statements): InvokedProcess {
        $process = Process::env(['TEST_DB' => json_encode([config('database.connections.pgsql'), $this->workspace->id, $statements])])->start([PHP_BINARY, '-r', <<<'PHP'
            [$db, $workspace, $statements] = json_decode(getenv('TEST_DB'), true);
            $pdo = new PDO("pgsql:host={$db['host']};port={$db['port']};dbname={$db['database']}", $db['username'], $db['password']);
            $pdo->prepare("select set_config('app.workspace_id', ?, false)")->execute([$workspace]);
            $pdo->beginTransaction();
            foreach ($statements as $i => [$sql, $bindings]) {
                $pdo->prepare($sql)->execute($bindings);
                echo $i + 1;
                usleep(400_000);
            }
            $pdo->commit();
            PHP]);
        $process->waitUntil(fn (string $type, string $output) => str_contains($output, '1'));

        return $process;
    };
});

afterEach(function () {
    DB::statement('set lock_timeout = 0');
    DB::purge('second');
    DB::table('workspaces')->where('id', $this->workspace->id)->delete();
    DB::table('users')->where('id', $this->workspace->owner_id)->delete();
});

it('keeps an account as it is until the entry on it is written', function () {
    $change = fn (string $action, mixed ...$with) => fn () => ($this->in)(fn () => app($action)->handle($this->account, ...$with));
    ($this->second)(function () {
        DB::beginTransaction();
        ($this->in)(fn () => app(EntryAccounts::class)->one($this->account->id));
    });
    DB::statement("set lock_timeout = '100ms'");

    expect($change(DeleteAccount::class))->toThrow($this->waits)
        ->and($change(ArchiveAccount::class))->toThrow($this->waits)
        ->and($change(UpdateAccount::class, ['currency' => 'USD', 'opening_balance' => Money::of(1, 'USD')]))->toThrow($this->waits)
        ->and($change(UpdateAccount::class, ['visibility' => 'private']))->toThrow($this->waits)
        // Also a change of the currency that forgets to lock first.
        ->and(fn () => ($this->in)(fn () => DB::table('accounts')->where('id', $this->account->id)->update(['currency' => 'USD'])))->toThrow($this->waits)
        // Another entry, a new name and a new opening balance have nothing to wait for.
        ->and(($this->in)(fn () => DB::transaction(fn () => app(EntryAccounts::class)->one($this->account->id)))->id)->toBe($this->account->id)
        ->and($change(UpdateAccount::class, ['name' => 'Safe', 'opening_balance' => Money::of(1100, 'EGP')])()->name)->toBe('Safe')
        ->and(($this->move)(5)()->current_balance->amount)->toBe(1105);

    ($this->second)(fn () => DB::commit());
    expect($change(ArchiveAccount::class)()->is_archived)->toBeTrue();
});

it('waits for a change of the account and decides on what it left', function (string $change, string $message) {
    $other = ($this->meanwhile)([
        ['select 1 from accounts where id = ? for update', [$this->account->id]],
        ["update accounts set {$change} where id = ?", [$this->account->id]],
    ]);

    expect(fn () => ($this->in)(fn () => DB::transaction(fn () => app(EntryAccounts::class)->one($this->account->id))))
        ->toThrow(fn (ApiException $e) => expect($e->details['fields'])->toBe(['account_id' => [__('accounts::errors.'.$message)]]));
    expect($other->wait()->errorOutput())->toBe('');
})->with([
    'deleted' => ['deleted_at = now()', 'account_unknown'],
    'archived' => ['is_archived = true', 'account_is_archived'],
]);

it('does not take an entry of others on an account that is becoming private', function () {
    $member = Tenants::member($this->workspace);
    $other = ($this->meanwhile)([
        ['select 1 from accounts where id = ? for update', [$this->account->id]],
        ["update accounts set visibility = 'private', owner_user_id = ? where id = ?", [$this->workspace->owner_id, $this->account->id]],
    ]);

    expect(fn () => Tenants::within($this->workspace, fn () => DB::transaction(fn () => app(EntryAccounts::class)->one($this->account->id)), as: $member))
        ->toThrow(fn (ApiException $e) => expect($e->details['fields'])->toBe(['account_id' => [__('accounts::errors.account_unknown')]]));
    expect($other->wait()->errorOutput())->toBe('');
    // The workspace goes with the afterEach, the member has to go here.
    DB::table('workspace_members')->where('user_id', $member->id)->delete();
    DB::table('users')->where('id', $member->id)->delete();
});

it('loses no movement when two move one balance at once', function () {
    $other = ($this->meanwhile)([['update accounts set current_balance_amount = current_balance_amount + 30 where id = ?', [$this->account->id]]]);

    expect(($this->move)(-5)()->current_balance->amount)->toBe(1025);
    expect($other->wait()->errorOutput())->toBe('')->and(($this->balance)())->toBe(1025);
});

it('adds the difference of a new opening balance to what others moved meanwhile', function () {
    $other = ($this->meanwhile)([['update accounts set current_balance_amount = current_balance_amount + 30 where id = ?', [$this->account->id]]]);

    ($this->in)(fn () => app(UpdateAccount::class)->handle($this->account, ['opening_balance' => Money::of(1500, 'EGP')]));

    expect($other->wait()->errorOutput())->toBe('')->and(($this->balance)())->toBe(1530);
});

it('locks the accounts of a transfer in the order of their ids, whatever the order they come in', function () {
    $second = Accounts::make($this->workspace);
    $lock = fn (Account $account) => ['select 1 from accounts where id = ? for no key update', [$account->id]];
    // The other one goes from the first to the second. Taken the other way around, each would hold what the other needs.
    $other = ($this->meanwhile)([$lock($this->account), $lock($second), ['update accounts set current_balance_amount = current_balance_amount + 30', []]]);

    ($this->in)(fn () => DB::transaction(fn () => app(AccountBalances::class)->moveMany([[$second->id, Money::of(-7, 'EGP')], [$this->account->id, Money::of(7, 'EGP')]])));

    expect($other->wait()->errorOutput())->toBe('')->and(($this->balance)())->toBe(1037)->and(($this->balance)($second))->toBe(23);
});

it('lets two entries on one account finish while somebody waits to archive it', function () {
    // Both hold the account and then move its balance, as every entry does. A stronger lock for the balance would
    // leave each waiting for the other.
    $entry = [
        ['select 1 from accounts where id = ? for key share', [$this->account->id]],
        ['select 1 from accounts where id = ? for no key update', [$this->account->id]],
        ['update accounts set current_balance_amount = current_balance_amount + 30 where id = ?', [$this->account->id]],
    ];
    $other = ($this->meanwhile)($entry);

    ($this->in)(fn () => DB::transaction(function () {
        $account = app(EntryAccounts::class)->one($this->account->id);
        $this->archive = Process::env(['TEST_DB' => json_encode([config('database.connections.pgsql'), $this->workspace->id, $account->id])])->start([PHP_BINARY, '-r', <<<'PHP'
            [$db, $workspace, $id] = json_decode(getenv('TEST_DB'), true);
            $pdo = new PDO("pgsql:host={$db['host']};port={$db['port']};dbname={$db['database']}", $db['username'], $db['password']);
            $pdo->prepare("select set_config('app.workspace_id', ?, false)")->execute([$workspace]);
            $pdo->beginTransaction();
            $pdo->prepare('select 1 from accounts where id = ? for update')->execute([$id]);
            $pdo->prepare('update accounts set is_archived = true where id = ?')->execute([$id]);
            $pdo->commit();
            PHP]);
        usleep(600_000);
        app(AccountBalances::class)->move($account->id, Money::of(-5, 'EGP'));
    }));

    expect($other->wait()->errorOutput())->toBe('')->and($this->archive->wait()->errorOutput())->toBe('')->and(($this->balance)())->toBe(1025)
        ->and(($this->in)(fn () => Account::query()->findOrFail($this->account->id)->is_archived))->toBeTrue();
});

it('keeps the holder of a new custody a member until it is stored', function () {
    DB::table('workspaces')->where('id', $this->workspace->id)->update(['type' => 'business', 'persona' => 'business']);
    $this->workspace->refresh();
    $make = fn () => ($this->in)(fn () => app(CreateAccount::class)->handle(['type' => 'custody', 'name' => 'Site', 'currency' => 'EGP', 'holder_user_id' => $this->workspace->owner_id]));
    $other = ($this->meanwhile)([["update workspace_members set status = 'suspended' where user_id = ?", [$this->workspace->owner_id]]]);

    expect($make)->toThrow(fn (ApiException $e) => expect(array_keys($e->details['fields']))->toBe(['holder_user_id']));
    expect($other->wait()->errorOutput())->toBe('');
});

it('shows the listener of a changed visibility every entry that was being written', function () {
    $seen = null;
    Event::listen(AccountVisibilityChanged::class, function () use (&$seen) {
        $seen = DB::table('categories')->where('name', 'An entry')->count();
    });
    // Any row of the workspace stands for the entry. Its writer holds the account first.
    $other = ($this->meanwhile)([
        ['select 1 from accounts where id = ? for key share', [$this->account->id]],
        ["update categories set name = 'An entry' where workspace_id = ? and default_key = 'food'", [$this->workspace->id]],
    ]);

    ($this->in)(fn () => app(UpdateAccount::class)->handle($this->account, ['visibility' => 'private']));

    expect($other->wait()->errorOutput())->toBe('')->and($seen)->toBe(1);
});

it('needs the transaction of the caller', function () {
    expect(fn () => ($this->in)(fn () => app(EntryAccounts::class)->one($this->account->id)))->toThrow(LogicException::class)
        ->and(fn () => ($this->in)(fn () => app(AccountBalances::class)->move($this->account->id, Money::of(1, 'EGP'))))->toThrow(LogicException::class);
});

// Here and not in AccountTest: the refused query would end the transaction that test runs in.
it('refuses a cursor written by hand', function (array $position) {
    Tenants::as($this, $this->workspace->owner, $this->workspace)->getJson('/api/v1/accounts?cursor='.(new Cursor($position))->encode())
        ->assertValidationFailed(['cursor'])->assertContract();
})->with([
    'a text for a position' => [['sort' => 'abc', 'accounts.id' => 'x']],
    'a number too large' => [['sort' => 99999999999999, 'accounts.id' => 'x']],
    'only half of it' => [['sort' => 1]],
]);
