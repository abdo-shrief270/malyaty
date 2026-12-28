<?php

use App\Modules\Contacts\Actions\ChangeSettledAmount;
use App\Modules\Contacts\Actions\CreateDue;
use App\Modules\Contacts\Actions\DeleteContact;
use App\Modules\Contacts\Actions\SaveContact;
use App\Modules\Contacts\Actions\UpdateDue;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Support\EntryContacts;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

require_once __DIR__.'/Helpers.php';

// Two real connections. A second one sees only what is committed, so these tests leave the transaction of the test
// and clean up themselves.
beforeEach(function () {
    DB::rollBack();
    $this->workspace = Tenants::workspace();
    $this->in = fn (Closure $callback) => Tenants::within($this->workspace, $callback, as: $this->workspace->owner);
    $this->contact = contactOf($this->workspace);
    $this->createDue = fn () => ($this->in)(fn () => app(CreateDue::class)->handle([...dueData($this->contact), 'amount' => Money::of(100, 'EGP')]));
    // Another process that runs the statements in a transaction, keeps it open for half a second and then commits.
    $this->meanwhile = function (string $sql, array $bindings): InvokedProcess {
        $process = Process::env(['TEST_DB' => json_encode([config('database.connections.pgsql'), $this->workspace->id, $sql, $bindings])])->start([PHP_BINARY, '-r', <<<'PHP'
            [$db, $workspace, $sql, $bindings] = json_decode(getenv('TEST_DB'), true);
            $pdo = new PDO("pgsql:host={$db['host']};port={$db['port']};dbname={$db['database']}", $db['username'], $db['password']);
            $pdo->prepare("select set_config('app.workspace_id', ?, false)")->execute([$workspace]);
            $pdo->beginTransaction();
            $pdo->prepare($sql)->execute($bindings);
            echo 'held';
            usleep(500_000);
            $pdo->commit();
            PHP]);
        $process->waitUntil(fn (string $type, string $output) => $output === 'held');

        return $process;
    };
    $this->refused = fn (int $status, string $code) => fn (ApiException $e) => expect([$e->status, $e->errorCode])->toBe([$status, $code]);
});

afterEach(function () {
    DB::table('workspaces')->where('id', $this->workspace->id)->delete();
    DB::table('users')->where('id', $this->workspace->owner_id)->delete();
});

it('settles no more than is owed when two pay at once', function () {
    $due = ($this->createDue)();
    $other = ($this->meanwhile)("update dues set settled_amount = 60, status = 'partial' where id = ?", [$due->id]);

    // It was read as open, with nothing settled.
    expect(fn () => ($this->in)(fn () => app(ChangeSettledAmount::class)->handle($due, Money::of(60, 'EGP'))))->toThrow(($this->refused)(409, 'due_over_settled'));
    expect($other->wait()->errorOutput())->toBe('');
    expect(($this->in)(fn () => app(ChangeSettledAmount::class)->handle($due, Money::of(40, 'EGP')))->status)->toBe('settled');
});

it('decides about a change on what a payment left behind', function (array $change, string $code) {
    $due = ($this->createDue)();
    $other = ($this->meanwhile)("update dues set settled_amount = 60, status = 'partial' where id = ?", [$due->id]);
    $data = array_map(fn (mixed $value) => is_int($value) ? Money::of($value, 'EGP') : $value, $change);

    expect(fn () => ($this->in)(fn () => app(UpdateDue::class)->handle($due, $data)))->toThrow(fn (ApiException $e) => expect($e->errorCode)->toBe($code));
    expect($other->wait()->errorOutput())->toBe('');
})->with([
    'cancelling' => [['is_cancelled' => true], 'due_has_payments'],
    'the other direction' => [['direction' => 'payable'], 'due_has_payments'],
    'a lower amount' => [['amount' => 59], 'validation_failed'],
]);

it('does not pay a due that is being cancelled', function () {
    $due = ($this->createDue)();
    $other = ($this->meanwhile)("update dues set status = 'cancelled' where id = ?", [$due->id]);

    expect(fn () => ($this->in)(fn () => app(ChangeSettledAmount::class)->handle($due, Money::of(1, 'EGP'))))->toThrow(($this->refused)(409, 'due_cancelled'));
    expect($other->wait()->errorOutput())->toBe('');
});

it('lets two payments write their rows first and lock the due after', function () {
    $due = ($this->createDue)();
    // What the foreign key of another payment's row holds on the due.
    $other = ($this->meanwhile)('select 1 from dues where id = ? for key share', [$due->id]);
    DB::statement("set lock_timeout = '100ms'");

    expect(($this->in)(fn () => app(ChangeSettledAmount::class)->handle($due, Money::of(1, 'EGP')))->status)->toBe('partial');
    DB::statement('reset lock_timeout');
    expect($other->wait()->errorOutput())->toBe('');
});

it('does not delete a due while something is added to it, and says so', function (string $lock) {
    $due = ($this->createDue)();
    $other = ($this->meanwhile)("select 1 from dues where id = ? for {$lock}", [$due->id]);
    $delete = fn () => Tenants::as($this, $this->workspace->owner, $this->workspace)->deleteJson("/api/v1/dues/{$due->id}");

    $delete()->assertApiError(409, 'due_busy')->assertContract();
    expect($other->wait()->errorOutput())->toBe('');
    $delete()->assertNoContent();
    $delete()->assertApiError(404, 'not_found');
})->with(['a payment' => 'key share', 'a file' => 'share']);

it('does not delete a contact while a due is written for it', function () {
    $other = ($this->meanwhile)("insert into dues (id, workspace_id, contact_id, direction, kind, title, amount, currency) values ('01jzzzzzzzzzzzzzzzzzzzzzzz', ?, ?, 'payable', 'other', 'X', 1, 'EGP')", [$this->workspace->id, $this->contact->id]);

    expect(fn () => ($this->in)(fn () => app(DeleteContact::class)->handle($this->contact)))->toThrow(($this->refused)(409, 'contact_in_use'));
    expect($other->wait()->errorOutput())->toBe('');
});

it('finds no contact that is being deleted', function () {
    // As DeleteContact does it: the lock, then the mark.
    $other = ($this->meanwhile)('with held as (select id from contacts where id = ? for update) update contacts set deleted_at = now() from held where contacts.id = held.id', [$this->contact->id]);

    expect($this->createDue)->toThrow(($this->refused)(422, 'validation_failed'));
    expect($other->wait()->errorOutput())->toBe('');
});

it('holds a contact for a row, and lets everything but a delete pass', function () {
    config(['database.connections.second' => config('database.connections.pgsql')]);
    DB::setDefaultConnection('second');
    DB::beginTransaction();
    ($this->in)(fn () => app(EntryContacts::class)->one($this->contact->id));
    DB::setDefaultConnection('pgsql');
    DB::statement("set lock_timeout = '100ms'");

    expect(fn () => ($this->in)(fn () => app(DeleteContact::class)->handle($this->contact)))->toThrow(fn (QueryException $e) => expect($e->getCode())->toBe('55P03'))
        ->and(($this->in)(fn () => app(SaveContact::class)->handle($this->contact, ['name' => 'Renamed', 'is_archived' => true]))->name)->toBe('Renamed');

    DB::connection('second')->commit();
    DB::purge('second');
    ($this->in)(fn () => app(DeleteContact::class)->handle($this->contact));
    DB::statement('reset lock_timeout');
    expect(($this->in)(fn () => Contact::query()->find($this->contact->id)))->toBeNull();
});

it('needs the transaction of the caller to hold a contact', function () {
    expect(fn () => ($this->in)(fn () => app(EntryContacts::class)->one($this->contact->id)))->toThrow(LogicException::class);
});

it('links a member to one contact when two are linked at once', function () {
    $second = contactOf($this->workspace, 'Second');
    $other = ($this->meanwhile)('update contacts set linked_user_id = ? where id = ?', [$this->workspace->owner_id, $second->id]);

    expect(fn () => ($this->in)(fn () => app(SaveContact::class)->handle($this->contact, ['linked_user_id' => $this->workspace->owner_id])))
        ->toThrow(fn (ApiException $e) => expect($e->details['fields'])->toBe(['linked_user_id' => [__('contacts::errors.linked_user_taken')]]));
    expect($other->wait()->errorOutput())->toBe('');
});
