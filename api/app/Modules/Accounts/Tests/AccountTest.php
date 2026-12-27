<?php

use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Support\AccountRules;
use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    $this->owner = $this->workspace->owner;
    $this->client = fn ($user = null, $workspace = null) => Tenants::as($this, $user ?? $this->owner, $workspace ?? $this->workspace);
    $this->post = fn (array $data, $user = null) => ($this->client)($user)->postJson('/api/v1/accounts', ['type' => 'cash', 'name' => 'Wallet', 'currency' => 'EGP', ...$data]);
    $this->patch = fn (string $id, array $data, $user = null) => ($this->client)($user)->patchJson("/api/v1/accounts/{$id}", $data);
    $this->row = fn (string $id): ?Account => Tenants::within($this->workspace, fn () => Account::query()->find($id));
});

it('creates, shows, changes and deletes an account', function () {
    $created = ($this->post)([
        'type' => 'bank', 'name' => 'حساب المرتب', 'opening_balance' => ['amount' => 1250050, 'currency' => 'EGP'], 'opening_on' => '2026-01-31',
        'institution' => 'CIB', 'last_four' => '0042',
    ])->assertCreated()->assertContract()
        ->assertJsonPath('data.name', 'حساب المرتب')
        ->assertJsonPath('data.opening_balance', ['amount' => 1250050, 'currency' => 'EGP'])
        ->assertJsonPath('data.current_balance', ['amount' => 1250050, 'currency' => 'EGP'])
        ->assertJsonPath('data.opening_on', '2026-01-31')
        ->assertJsonPath('data.last_four', '0042')
        ->assertJsonPath('data.visibility', 'workspace')
        ->assertJsonPath('data.owner_user_id', null)
        ->assertJsonPath('data.holder', null)
        ->assertJsonPath('data.is_archived', false)
        ->assertJsonPath('data.can', ['update' => true, 'delete' => true, 'archive' => true, 'change_visibility' => true, 'reconcile' => true])
        ->assertJsonPath('meta.modules_enabled', []);
    $id = $created->json('data.id');

    ($this->client)()->getJson("/api/v1/accounts/{$id}")->assertOk()->assertContract()->assertJsonPath('data', $created->json('data'));
    ($this->patch)($id, ['name' => 'Salary', 'institution' => null, 'last_four' => null, 'include_in_safe_to_spend' => false])
        ->assertOk()->assertContract()->assertJsonPath('data.name', 'Salary')->assertJsonPath('data.last_four', null)->assertJsonPath('data.include_in_safe_to_spend', false);
    // The same again changes nothing and logs nothing.
    ($this->patch)($id, [
        'name' => 'Salary', 'currency' => 'EGP', 'opening_balance' => ['amount' => 1250050, 'currency' => 'EGP'], 'opening_on' => '2026-01-31',
        'visibility' => 'workspace', 'is_archived' => false, 'sort' => 1, 'include_in_safe_to_spend' => false,
    ])->assertOk();
    ($this->client)()->deleteJson("/api/v1/accounts/{$id}")->assertNoContent()->assertContract();
    ($this->client)()->getJson("/api/v1/accounts/{$id}")->assertApiError(404, 'not_found')->assertContract();
    expect(Tenants::within($this->workspace, fn () => Account::onlyTrashed()->find($id)))->not->toBeNull();

    $log = Tenants::within($this->workspace, fn () => ActivityLog::query()->where('subject_id', $id)->orderBy('id')->get());
    expect($log->pluck('action')->all())->toBe(['account.created', 'account.updated', 'account.deleted'])
        ->and($log->pluck('private_to')->unique()->all())->toBe([null])
        ->and($log[1]->changes['name'])->toEqual(['old' => 'حساب المرتب', 'new' => 'Salary']);
});

it('has the defaults of its type', function (string $type, bool $spendable) {
    Carbon::setTestNow('2026-03-31 22:30:00'); // Already 1 April in Cairo.
    $workspace = Tenants::workspace($this->owner, ['type' => 'business', 'base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    $data = ['type' => $type, 'name' => 'X', 'currency' => 'EGP', ...($type === 'custody' ? ['holder_user_id' => $this->owner->id] : [])];

    ($this->client)(null, $workspace)->postJson('/api/v1/accounts', $data)->assertCreated()->assertContract()
        ->assertJsonPath('data.include_in_safe_to_spend', $spendable)
        ->assertJsonPath('data.opening_on', '2026-04-01')
        ->assertJsonPath('data.current_balance.amount', 0);
    ($this->client)(null, $workspace)->postJson('/api/v1/accounts', [...$data, 'include_in_safe_to_spend' => ! $spendable])
        ->assertCreated()->assertJsonPath('data.include_in_safe_to_spend', ! $spendable);
})->with([['cash', true], ['bank', true], ['wallet', true], ['credit_card', false], ['custody', false]]);

it('refuses an account that cannot be', function (array $change, string $field) {
    ($this->post)($change)->assertValidationFailed([$field])->assertContract();
})->with([
    'no name' => [['name' => ''], 'name'],
    'a NUL byte in the name' => [['name' => "a\0b"], 'name'],
    'a long name' => [['name' => str_repeat('ا', 101)], 'name'],
    'an unknown type' => [['type' => 'loan'], 'type'],
    'no currency' => [['currency' => null], 'currency'],
    'an unknown currency' => [['currency' => 'XXX'], 'currency'],
    'a currency in small letters' => [['currency' => 'egp'], 'currency'],
    'a list for a currency' => [['currency' => ['EGP']], 'currency'],
    'a float for a balance' => [['opening_balance' => ['amount' => 12.5, 'currency' => 'EGP']], 'opening_balance'],
    'a balance in another currency' => [['opening_balance' => ['amount' => 12, 'currency' => 'USD']], 'opening_balance'],
    'a balance no client can hold' => [['opening_balance' => ['amount' => AccountRules::MAX_AMOUNT + 1, 'currency' => 'EGP']], 'opening_balance'],
    'the lowest number there is' => [['opening_balance' => ['amount' => PHP_INT_MIN, 'currency' => 'EGP']], 'opening_balance'],
    'a credit card with money on it' => [['type' => 'credit_card', 'opening_balance' => ['amount' => 1, 'currency' => 'EGP']], 'opening_balance'],
    'a day that is none' => [['opening_on' => '2026-02-30'], 'opening_on'],
    'the year 0' => [['opening_on' => '0000-01-01'], 'opening_on'],
    'a day in the future' => [['opening_on' => '2999-01-01'], 'opening_on'],
    'an unknown visibility' => [['visibility' => 'secret'], 'visibility'],
    'a custody in a personal workspace' => [['type' => 'custody'], 'type'],
    'a holder of something else' => [['holder_user_id' => '01jabcdefghjkmnpqrstvwxyz0'], 'holder_user_id'],
    'a balance that is not theirs to set' => [['current_balance' => ['amount' => 5, 'currency' => 'EGP']], 'current_balance'],
    'an owner' => [['owner_user_id' => '01jabcdefghjkmnpqrstvwxyz0'], 'owner_user_id'],
    'a branch' => [['branch_id' => '01jabcdefghjkmnpqrstvwxyz0'], 'branch_id'],
]);

it('takes today in the timezone of the workspace and no day after it', function () {
    Carbon::setTestNow('2026-03-31 22:30:00');

    ($this->post)(['opening_on' => '2026-04-01'])->assertCreated();
    ($this->post)(['opening_on' => '2026-04-02'])->assertValidationFailed(['opening_on'])->assertContract();
});

it('never takes a whole card or account number', function (mixed $lastFour) {
    $response = ($this->post)(['last_four' => $lastFour])->assertValidationFailed(['last_four'])->assertContract();

    expect($response->json('error.details.fields.last_four'))->toBe([__('accounts::errors.last_four_only')])
        ->and($response->getContent())->not->toContain('4111');
    $id = ($this->post)(['last_four' => '1111'])->json('data.id');
    ($this->patch)($id, ['last_four' => $lastFour])->assertValidationFailed(['last_four'])->assertContract();
    expect(($this->row)($id)->last_four)->toBe('1111');
})->with(['4111111111111111', '4111 1111 1111 1111', '41111', '411', '٤١١١', 'abcd', 4111, 'a list' => [['4111', '4111']]]);

it('refuses a number in the name of the institution', function (string $institution) {
    ($this->post)(['institution' => $institution])->assertValidationFailed(['institution'])->assertContract()
        ->assertJsonPath('error.details.fields.institution', [__('accounts::errors.institution_with_number')]);
})->with(['CIB 4111 1111 1111 1111', 'EG380019000500000000263180002', '٤١١١١١١١١١١١١١١١']);

it('moves the current balance by the difference when the opening balance changes', function () {
    $account = Accounts::make($this->workspace, openingBalance: 10000);
    Tenants::within($this->workspace, fn () => Account::query()->whereKey($account->id)->update(['current_balance_amount' => 7500]));

    ($this->patch)($account->id, ['opening_balance' => ['amount' => 12000, 'currency' => 'EGP']])->assertOk()->assertContract()
        ->assertJsonPath('data.opening_balance.amount', 12000)->assertJsonPath('data.current_balance.amount', 9500);
    ($this->patch)($account->id, ['opening_balance' => ['amount' => -500, 'currency' => 'EGP']])->assertOk()
        ->assertJsonPath('data.current_balance.amount', -3000);
    ($this->patch)($account->id, ['opening_balance' => ['amount' => -500, 'currency' => 'USD']])->assertValidationFailed(['opening_balance'])->assertContract();

    $log = Tenants::within($this->workspace, fn () => ActivityLog::query()->where('action', 'account.updated')->orderBy('id')->first());
    expect($log->changes)->toEqual([
        'opening_balance_amount' => ['old' => 10000, 'new' => 12000],
        'current_balance_amount' => ['old' => 7500, 'new' => 9500],
    ]);
});

it('refuses an opening balance that makes the current one too large', function () {
    $account = Accounts::make($this->workspace);
    Tenants::within($this->workspace, fn () => Account::query()->whereKey($account->id)->update(['current_balance_amount' => 1]));

    ($this->patch)($account->id, ['opening_balance' => ['amount' => AccountRules::MAX_AMOUNT, 'currency' => 'EGP']])
        ->assertApiError(422, 'balance_out_of_range')->assertContract()->assertJsonPath('error.details.currency', 'EGP');
    expect(($this->row)($account->id)->current_balance->amount)->toBe(1);
});

it('keeps the opening balance of a credit card at or below zero', function () {
    $card = Accounts::make($this->workspace, ['type' => 'credit_card'], -50000);

    ($this->patch)($card->id, ['opening_balance' => ['amount' => 1, 'currency' => 'EGP']])->assertValidationFailed(['opening_balance'])->assertContract();
    ($this->patch)($card->id, ['opening_balance' => ['amount' => 0, 'currency' => 'EGP']])->assertOk()->assertJsonPath('data.current_balance.amount', 0);
});

it('changes the currency of an account nothing uses', function () {
    $empty = Accounts::make($this->workspace);
    ($this->patch)($empty->id, ['currency' => 'USD'])->assertOk()->assertContract()
        ->assertJsonPath('data.currency', 'USD')->assertJsonPath('data.current_balance', ['amount' => 0, 'currency' => 'USD']);

    $full = Accounts::make($this->workspace, openingBalance: 100000);
    // 1,000.00 pounds are not 100.000 dinars.
    ($this->patch)($full->id, ['currency' => 'KWD'])->assertValidationFailed(['opening_balance'])->assertContract();
    ($this->patch)($full->id, ['currency' => 'KWD', 'opening_balance' => ['amount' => 5, 'currency' => 'EGP']])->assertValidationFailed(['opening_balance']);
    ($this->patch)($full->id, ['currency' => 'KWD', 'opening_balance' => ['amount' => 1000000, 'currency' => 'KWD']])->assertOk()->assertContract()
        ->assertJsonPath('data.opening_balance', ['amount' => 1000000, 'currency' => 'KWD'])
        ->assertJsonPath('data.current_balance', ['amount' => 1000000, 'currency' => 'KWD']);
});

it('refuses to change what is fixed', function (array $change, string $field) {
    $account = Accounts::make($this->workspace);

    ($this->patch)($account->id, $change)->assertValidationFailed([$field])->assertContract();
})->with([
    'the type' => [['type' => 'bank'], 'type'],
    'the holder' => [['holder_user_id' => '01jabcdefghjkmnpqrstvwxyz0'], 'holder_user_id'],
    'the type, left empty' => [['type' => null], 'type'],
    'the holder, left empty' => [['holder_user_id' => ''], 'holder_user_id'],
    'the current balance' => [['current_balance' => ['amount' => 5, 'currency' => 'EGP']], 'current_balance'],
    'archiving here' => [['is_archived' => true], 'is_archived'],
    'an empty name' => [['name' => null], 'name'],
    'a position below zero' => [['sort' => -1], 'sort'],
    'a position too far' => [['sort' => 1000001], 'sort'],
    'a day in the future' => [['opening_on' => '2999-01-01'], 'opening_on'],
]);

it('archives an account and restores it', function () {
    $account = Accounts::make($this->workspace, openingBalance: 500);
    $archive = fn () => ($this->client)()->postJson("/api/v1/accounts/{$account->id}/archive")->assertOk()->assertContract();

    $archive()->assertJsonPath('data.is_archived', true)->assertJsonPath('data.current_balance.amount', 500);
    $archive()->assertJsonPath('data.is_archived', true);
    ($this->patch)($account->id, ['is_archived' => false])->assertOk()->assertContract()->assertJsonPath('data.is_archived', false);

    $log = Tenants::within($this->workspace, fn () => ActivityLog::query()->where('subject_id', $account->id)->orderBy('id')->pluck('action')->all());
    expect($log)->toBe(['account.created', 'account.archived', 'account.updated']);
});

it('makes a custody for an active member of a business workspace only', function () {
    $workspace = Tenants::workspace($this->owner, ['type' => 'business']);
    $holder = Tenants::member($workspace);
    $suspended = Tenants::member($workspace);
    Tenants::within($workspace, fn () => WorkspaceMember::query()->where('user_id', $suspended->id)->update(['status' => WorkspaceMember::SUSPENDED]));
    $stranger = Tenants::workspace()->owner;
    $post = fn (array $data) => ($this->client)(null, $workspace)->postJson('/api/v1/accounts', ['type' => 'custody', 'name' => 'Site', 'currency' => 'EGP', ...$data]);

    $messages = array_map(
        fn (?string $id) => $post(['holder_user_id' => $id])->assertValidationFailed(['holder_user_id'])->assertContract()->json('error.details.fields'),
        [null, $suspended->id, $stranger->id, '01jabcdefghjkmnpqrstvwxyz0'],
    );
    expect(array_unique($messages, SORT_REGULAR))->toHaveCount(1);
    $post(['holder_user_id' => $holder->id, 'visibility' => 'private'])->assertValidationFailed(['visibility'])->assertContract();

    $id = $post(['holder_user_id' => strtoupper($holder->id)])->assertCreated()->assertContract()
        ->assertJsonPath('data.holder', ['id' => $holder->id, 'name' => $holder->name])
        ->assertJsonPath('data.can.change_visibility', false)->json('data.id');
    ($this->client)(null, $workspace)->patchJson("/api/v1/accounts/{$id}", ['visibility' => 'private'])->assertApiError(403, 'forbidden');

    // Whoever held it is still named after they closed their user account.
    $holder->delete();
    ($this->client)(null, $workspace)->getJson('/api/v1/accounts')->assertOk()->assertContract()->assertJsonPath('data.0.holder.name', $holder->name);
});

it('lists in the order people chose, page by page', function () {
    $ids = array_map(fn (string $name) => Accounts::make($this->workspace, ['name' => $name])->id, ['a', 'b', 'c', 'd']);
    ($this->patch)($ids[3], ['sort' => 0])->assertOk();
    ($this->patch)($ids[2], ['sort' => 1])->assertOk(); // Beside a, which is older.

    $seen = [];
    $cursor = '';
    do {
        $page = ($this->client)()->getJson('/api/v1/accounts?limit=1&cursor='.$cursor)->assertOk()->assertContract();
        $seen = [...$seen, ...$page->json('data.*.id')];
        $cursor = $page->json('meta.next_cursor');
    } while ($cursor !== null);

    expect($seen)->toBe([$ids[3], $ids[0], $ids[2], $ids[1]]);
});

it('filters the list', function () {
    $cash = Accounts::make($this->workspace);
    $bank = Accounts::make($this->workspace, ['type' => 'bank', 'currency' => 'USD', 'visibility' => 'private']);
    $old = Accounts::make($this->workspace, ['type' => 'bank']);
    ($this->client)()->postJson("/api/v1/accounts/{$old->id}/archive")->assertOk();
    $list = fn (string $query) => ($this->client)()->getJson('/api/v1/accounts?'.$query)->assertOk()->assertContract()->json('data.*.id');

    expect($list(''))->toBe([$cash->id, $bank->id, $old->id])
        ->and($list('filter[type]=bank'))->toBe([$bank->id, $old->id])
        ->and($list('filter[is_archived]=false'))->toBe([$cash->id, $bank->id])
        ->and($list('filter[is_archived]=1'))->toBe([$old->id])
        ->and($list('filter[visibility]=private'))->toBe([$bank->id])
        ->and($list('filter[currency]=EGP&filter[type]=bank'))->toBe([$old->id])
        ->and($list('filter[currency]=&filter[type]='))->toHaveCount(3);
});

it('refuses a filter or a cursor that does not exist', function (string $query, string $field) {
    ($this->client)()->getJson('/api/v1/accounts?'.$query)->assertValidationFailed([$field])->assertContract();
})->with([
    ['filter[type]=loan', 'filter.type'],
    ['filter[type][]=bank', 'filter.type'],
    ['filter[currency]=XXX', 'filter.currency'],
    ['filter[currency][]=EGP', 'filter.currency'],
    ['filter[is_archived]=maybe', 'filter.is_archived'],
    ['filter[visibility]=mine', 'filter.visibility'],
    ['filter=bank', 'filter'],
    ['cursor=nonsense', 'cursor'],
    ['limit=0', 'limit'],
]);

it('needs a sign-in and a workspace', function (string $method, string $uri) {
    $this->json($method, $uri)->assertApiError(401, 'unauthenticated')->assertContract();

    ($this->client)(Tenants::workspace()->owner)->json($method, $uri)->assertApiError(403, 'workspace_forbidden')->assertContract();
})->with([
    ['GET', '/api/v1/accounts'],
    ['POST', '/api/v1/accounts'],
    ['GET', '/api/v1/accounts/01jabcdefghjkmnpqrstvwxyz0'],
    ['PATCH', '/api/v1/accounts/01jabcdefghjkmnpqrstvwxyz0'],
    ['DELETE', '/api/v1/accounts/01jabcdefghjkmnpqrstvwxyz0'],
    ['POST', '/api/v1/accounts/01jabcdefghjkmnpqrstvwxyz0/archive'],
]);

it('neither reads nor changes an account of another workspace', function () {
    $other = Tenants::workspace($this->owner);
    $theirs = Accounts::make($other, openingBalance: 700);

    ($this->client)()->getJson('/api/v1/accounts')->assertOk()->assertJsonPath('data', [])->assertJsonPath('meta.totals.net.amount', 0);
    ($this->client)()->getJson("/api/v1/accounts/{$theirs->id}")->assertApiError(404, 'not_found')->assertContract();
    ($this->patch)($theirs->id, ['name' => 'Taken'])->assertApiError(404, 'not_found')->assertContract();
    ($this->client)()->deleteJson("/api/v1/accounts/{$theirs->id}")->assertApiError(404, 'not_found')->assertContract();
    ($this->client)()->postJson("/api/v1/accounts/{$theirs->id}/archive")->assertApiError(404, 'not_found')->assertContract();

    $row = Tenants::within($other, fn () => Account::query()->findOrFail($theirs->id));
    expect($row->name)->toBe('Test account')->and($row->is_archived)->toBeFalse();
});

it('lets a viewer read and nothing else', function () {
    $viewer = Tenants::member($this->workspace, Role::VIEWER);
    $account = Accounts::make($this->workspace);

    ($this->client)($viewer)->getJson('/api/v1/accounts')->assertOk()->assertContract()
        ->assertJsonPath('data.0.can', ['update' => false, 'delete' => false, 'archive' => false, 'change_visibility' => false, 'reconcile' => false]);
    ($this->client)($viewer)->getJson("/api/v1/accounts/{$account->id}")->assertOk();
    ($this->post)([], $viewer)->assertApiError(403, 'forbidden')->assertContract();
    ($this->patch)($account->id, ['name' => 'X'], $viewer)->assertApiError(403, 'forbidden')->assertContract();
    ($this->client)($viewer)->deleteJson("/api/v1/accounts/{$account->id}")->assertApiError(403, 'forbidden')->assertContract();
    ($this->client)($viewer)->postJson("/api/v1/accounts/{$account->id}/archive")->assertApiError(403, 'forbidden')->assertContract();
});

it('shows nothing to a role without the permission', function () {
    $outsider = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Nothing', []));

    ($this->client)($outsider)->getJson('/api/v1/accounts')->assertApiError(403, 'forbidden')->assertContract();
    ($this->client)($outsider)->getJson('/api/v1/accounts/'.Accounts::make($this->workspace)->id)->assertApiError(403, 'forbidden')->assertContract();
});

it('lets a member add accounts and change their own, and an admin change every shared one', function () {
    $member = Tenants::member($this->workspace);
    $admin = Tenants::member($this->workspace, Role::ADMIN);
    $shared = Accounts::make($this->workspace);
    $own = ($this->post)([], $member)->assertCreated()->assertJsonPath('data.can', ['update' => true, 'delete' => true, 'archive' => true, 'change_visibility' => true, 'reconcile' => true])->json('data.id');

    ($this->patch)($own, ['name' => 'Mine'], $member)->assertOk();
    ($this->client)($member)->getJson("/api/v1/accounts/{$shared->id}")->assertJsonPath('data.can', ['update' => false, 'delete' => false, 'archive' => false, 'change_visibility' => false, 'reconcile' => true]);
    ($this->patch)($shared->id, ['name' => 'X'], $member)->assertApiError(403, 'forbidden');
    ($this->client)($member)->postJson("/api/v1/accounts/{$shared->id}/archive")->assertApiError(403, 'forbidden');
    ($this->client)($member)->deleteJson("/api/v1/accounts/{$shared->id}")->assertApiError(403, 'forbidden');

    ($this->client)($admin)->getJson("/api/v1/accounts/{$own}")->assertJsonPath('data.can', ['update' => true, 'delete' => true, 'archive' => true, 'change_visibility' => false, 'reconcile' => true]);
    ($this->patch)($own, ['name' => 'Ours'], $admin)->assertOk();
    ($this->client)($admin)->deleteJson("/api/v1/accounts/{$own}")->assertNoContent();
});

it('lists the accounts with as many queries for many as for few', function () {
    $workspace = Tenants::workspace($this->owner, ['type' => 'business']);
    $holder = Tenants::member($workspace);
    $count = function () use ($workspace): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        ($this->client)(null, $workspace)->getJson('/api/v1/accounts')->assertOk();

        return count(DB::getQueryLog());
    };
    $make = fn (string $currency) => Accounts::make($workspace, ['type' => 'custody', 'holder_user_id' => $holder->id, 'currency' => $currency], 100);
    $make('USD');
    $count();
    $few = $count();
    foreach (['EUR', 'GBP', 'SAR', 'KWD', 'USD'] as $currency) {
        $make($currency);
    }

    expect($count())->toBe($few);
});

it('is in the capabilities as a core module', function () {
    $capabilities = ($this->client)()->getJson('/api/v1/me/capabilities')->assertOk()->assertContract()->json();

    expect($capabilities['nav'])->toContain(['key' => 'accounts', 'route' => '/app/accounts', 'icon' => 'wallet'])
        ->and($capabilities['widgets'])->toContain(['key' => 'account_balances', 'size' => 'sm'])
        ->and($capabilities['modules']['accounts'])->toBe(['state' => 'enabled']);
});
