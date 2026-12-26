<?php

use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Support\EntryAccounts;
use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->workspace = Tenants::workspace();
    $this->owner = $this->workspace->owner;
    $this->member = Tenants::member($this->workspace);
    $this->many = fn (array $ids, array $current = [], $as = null) => Tenants::within($this->workspace, fn () => app(EntryAccounts::class)->many($ids, $current), as: $as ?? $this->owner);
    // The messages by field of the 422.
    $this->refused = function (Closure $call): array {
        try {
            $call();
        } catch (ApiException $e) {
            expect($e->status)->toBe(422)->and($e->errorCode)->toBe('validation_failed');

            return $e->details['fields'];
        }
        $this->fail('Nothing was refused.');
    };
});

it('gives the accounts by their field, in one query', function () {
    [$from, $to] = [Accounts::make($this->workspace), Accounts::make($this->workspace)];
    DB::enableQueryLog();

    $found = ($this->many)(['from' => $from->id, 'to' => Str::upper($to->id), 'again' => $from->id]);

    expect(array_map(fn (Account $account) => $account->id, $found))->toBe(['from' => $from->id, 'to' => $to->id, 'again' => $from->id])
        ->and(array_filter(DB::getQueryLog(), fn (array $query) => str_contains($query['query'], 'from "accounts"')))->toHaveCount(1)
        ->and(($this->many)([]))->toBe([]);
});

it('says the same about no account, one elsewhere, a deleted one and somebody else\'s private one', function () {
    $deleted = Accounts::make($this->workspace);
    Tenants::within($this->workspace, fn () => $deleted->delete());
    $archived = Accounts::make($this->workspace);
    Tenants::within($this->workspace, fn () => Account::query()->whereKey($archived->id)->update(['is_archived' => true]));
    $private = Accounts::make($this->workspace, ['visibility' => 'private'], as: $this->member);
    $message = fn (string $key): array => [__('accounts::errors.'.$key)];

    expect(($this->refused)(fn () => ($this->many)([
        'ok' => Accounts::make($this->workspace)->id, 'none' => '01jabcdefghjkmnpqrstvwxyz0', 'text' => "\0", 'elsewhere' => Accounts::make(Tenants::workspace())->id,
        'deleted' => $deleted->id, 'private' => $private->id, 'archived' => $archived->id,
    ])))->toBe([
        'none' => $message('account_unknown'), 'text' => $message('account_unknown'), 'elsewhere' => $message('account_unknown'),
        'deleted' => $message('account_unknown'), 'private' => $message('account_unknown'), 'archived' => $message('account_is_archived'),
    ]);

    // Its owner may use it. A job without an acting member may not, and neither may a row that had it already.
    expect(($this->many)(['x' => $private->id], as: $this->member)['x']->id)->toBe($private->id)
        ->and(($this->refused)(fn () => ($this->many)(['x' => $private->id], [$private->id])))->toBe(['x' => $message('account_unknown')])
        ->and(($this->refused)(fn () => Tenants::within($this->workspace, fn () => app(EntryAccounts::class)->one($private->id))))->toBe(['account_id' => $message('account_unknown')]);
});

it('lets a row keep its archived account, not take another one', function () {
    [$had, $other] = [Accounts::make($this->workspace), Accounts::make($this->workspace)];
    Tenants::within($this->workspace, fn () => Account::query()->update(['is_archived' => true]));
    $one = fn (string $id) => Tenants::within($this->workspace, fn () => app(EntryAccounts::class)->one($id, 'account', $had->id), as: $this->owner);

    expect($one($had->id)->id)->toBe($had->id)
        ->and(array_keys(($this->refused)(fn () => $one($other->id))))->toBe(['account']);
});
