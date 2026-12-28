<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Auth\Models\User;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Support\TransactionHold;
use App\Modules\Transactions\Support\TransactionHolds;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/../../Admin/Tests/Helpers.php';

// $this->member has a private account in every currency. $this->owner sees none of them, whatever the role.
beforeEach(function () {
    Carbon::setTestNow('2026-03-15 10:00:00');
    Storage::fake();
    Rates::feed('2026-03-14', ['EGP' => '50', 'EUR' => '0.8']);
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    $this->owner = $this->workspace->owner;
    $this->member = Tenants::member($this->workspace);
    $this->client = fn (User $user) => Tenants::as($this, $user, $this->workspace);
    $this->account = fn (string $name, string $currency = 'EGP', bool $isPrivate = false) => Accounts::make($this->workspace, ['name' => $name, 'currency' => $currency, ...($isPrivate ? ['visibility' => 'private'] : [])], 1000000, $this->member);
    $this->shared = ($this->account)('House');
    $this->secret = ($this->account)('Secret', isPrivate: true);
    $this->patch = fn (string $id, array $data) => ($this->client)($this->member)->patchJson("/api/v1/transactions/{$id}", $data);
    $this->attach = fn (string $id, string $name) => ($this->client)($this->member)->post('/api/v1/attachments', ['file' => UploadedFile::fake()->image($name), 'attachable_type' => 'transaction', 'attachable_id' => $id, 'kind' => 'receipt'], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
    // What the owner of the workspace reads in the log about it.
    $this->publicLog = fn () => (string) json_encode(Tenants::within($this->workspace, fn () => ActivityLog::query()->whereNull('private_to')->where('subject_type', 'transaction')->get(['subject_id', 'changes'])->all()));
});

afterEach(fn () => Transactions::assertBalanced($this->workspace));

it('does not turn a transfer around when its sides are not for the same people', function (Closure $accounts) {
    [$out, $in] = Transactions::transfer($this->workspace, $this->secret, $this->shared, 400, as: $this->member);
    $file = ($this->attach)($out->id, 'salary.jpg');
    $wanted = $accounts($this);
    ($this->patch)($out->id, $wanted)->assertValidationFailed([array_key_first($wanted)])->assertContract();
    expect(stored($this->workspace, $out)->account_id)->toBe($this->secret->id)->and(stored($this->workspace, $in)->account_id)->toBe($this->shared->id);
    foreach ([$out->id, $in->id] as $id) {
        expect(($this->client)($this->owner)->getJson("/api/v1/transactions/{$id}")->getContent())->not->toContain($file)->not->toContain('salary');
    }
})->with([
    'both' => [fn ($test) => ['from_account_id' => $test->shared->id, 'to_account_id' => $test->secret->id]],
    'the private one goes to the other side' => [fn ($test) => ['to_account_id' => $test->secret->id, 'from_account_id' => ($test->account)('Bank')->id]],
    'the shared one goes to the other side' => [fn ($test) => ['from_account_id' => $test->shared->id, 'to_account_id' => ($test->account)('Bank')->id]],
]);

it('turns one around when they are, or when each account stays on its side', function () {
    $other = ($this->account)('Other secret', isPrivate: true);
    [$out] = Transactions::transfer($this->workspace, $this->secret, $other, 400, as: $this->member);
    ($this->patch)($out->id, ['from_account_id' => $other->id, 'to_account_id' => $this->secret->id])->assertOk()->assertContract();
    expect([balanceOf($this->secret), balanceOf($other)])->toBe([1000400, 999600]);
    // It would become one with two sorts of sides.
    ($this->patch)($out->id, ['from_account_id' => $this->shared->id, 'to_account_id' => $other->id])->assertValidationFailed(['to_account_id']);

    [$out] = Transactions::transfer($this->workspace, $this->secret, $this->shared, 400, as: $this->member);
    ($this->patch)($out->id, ['to_account_id' => ($this->account)('Bank')->id])->assertOk();
    ($this->patch)($out->id, ['from_account_id' => $other->id])->assertOk();
});

it('lets a member share their own, and says nothing of what it had before', function () {
    [$old, $new] = [tagOf($this->workspace, 'divorce'), tagOf($this->workspace, 'house')];
    $id = Transactions::expense($this->workspace, $this->secret, 700, ['tag_ids' => [$old->id], 'description' => 'Lawyer'], $this->member)->id;
    ($this->patch)($id, ['account_id' => $this->shared->id, 'tag_ids' => [$new->id], 'description' => 'Paint'])->assertOk()->assertContract()->assertJsonPath('data.visibility', 'workspace')->assertJsonPath('data.tags.*.name', ['house']);
    expect(($this->publicLog)())->toContain($id)->not->toContain($old->id)->not->toContain('divorce')->not->toContain('Lawyer')->not->toContain($this->secret->id);
    ($this->client)($this->owner)->getJson("/api/v1/transactions/{$id}")->assertOk()->assertJsonPath('data.tags.*.name', ['house']);
});

it('does not say what the shared side of a transfer is worth when a hidden one says it', function (bool $isHiddenInPounds) {
    $dollars = ($this->account)('Dollars', 'USD', isPrivate: ! $isHiddenInPounds);
    $pounds = $isHiddenInPounds ? $this->secret : $this->shared;
    [$from, $to, $sent, $received] = [$dollars, $pounds, Money::of(1000, 'USD'), Money::of(43210, 'EGP')];
    if (! $isHiddenInPounds) {
        [$from, $to, $sent, $received] = [$pounds, $dollars, $received, $sent];
    }
    [$shared] = Transactions::transfer($this->workspace, $from, $to, $sent->amount, ['received' => $received], $this->member);
    $isTold = fn (User $user, bool $isIt) => array_map(function (array $row) use ($isIt) {
        expect([$row['base_amount'] !== null, $row['fx_rate'] !== null, $row['lines'][0]['base_amount'] !== null])->toBe([$isIt, $isIt, $isIt]);
    }, [
        ($this->client)($user)->getJson("/api/v1/transactions/{$shared->id}")->assertOk()->assertContract()->json('data'),
        collect(($this->client)($user)->getJson('/api/v1/transactions')->assertOk()->assertContract()->json('data'))->firstWhere('id', $shared->id),
    ]);
    // In pounds itself it is worth what it is, whatever the other side is.
    $isTold($this->owner, ! $isHiddenInPounds);
    $isTold($this->member, true);
    expect(($this->publicLog)())->toContain($shared->id)->not->toContain('base_amount')->not->toContain('fx_rate');
    if ($isHiddenInPounds) {
        expect(($this->client)($this->owner)->getJson("/api/v1/transactions/{$shared->id}")->getContent())->not->toContain('43210')
            ->and(($this->publicLog)())->not->toContain('43210');
    }
})->with(['the hidden side is in the base currency' => [true], 'the shared one is' => [false]]);

it('does not say what arrived is worth when a hidden side in another currency says it', function () {
    [$euros, $dollars] = [($this->account)('Euros', 'EUR', isPrivate: true), ($this->account)('Dollars', 'USD')];
    [, $in] = Transactions::transfer($this->workspace, $euros, $dollars, 8000, ['received' => Money::of(9900, 'USD')], $this->member);
    ($this->client)($this->owner)->getJson("/api/v1/transactions/{$in->id}")->assertOk()->assertContract()->assertJsonPath('data.base_amount', null)->assertJsonPath('data.fx_rate', null)->assertJsonPath('data.amount', money(9900, 'USD'));
    ($this->client)($this->member)->getJson("/api/v1/transactions/{$in->id}")->assertOk()->assertContract()->assertJsonPath('data.base_amount', money(500000));
    // The outgoing side has a rate of its own, which is no secret.
    [$out] = Transactions::transfer($this->workspace, $dollars, $euros, 1000, ['received' => Money::of(700, 'EUR')], $this->member);
    ($this->client)($this->owner)->getJson("/api/v1/transactions/{$out->id}")->assertOk()->assertJsonPath('data.base_amount', money(50000));
});

it('says that a hidden side is needed elsewhere to nobody who does not see it', function () {
    [$out, $in] = Transactions::transfer($this->workspace, $this->shared, $this->secret, 400, ['status' => 'draft'], $this->member);
    app(TransactionHolds::class)->register('settlement', fn (array $ids): array => array_fill_keys(array_intersect($ids, [$in->id]), new TransactionHold('It pays a due.')));
    ($this->client)($this->member)->getJson("/api/v1/transactions/{$out->id}")->assertOk()->assertJsonPath('data.in_use_by.module', 'settlement');
    ($this->client)($this->owner)->getJson("/api/v1/transactions/{$out->id}")->assertOk()->assertContract()->assertJsonPath('data.in_use_by', null);
    expect(($this->client)($this->owner)->getJson('/api/v1/transactions')->assertOk()->json('data.*.in_use_by'))->toBe([null]);
    foreach ([['patchJson', '', ['description' => 'x']], ['postJson', '/post', []], ['deleteJson', '', []]] as [$method, $path, $data]) {
        $refused = ($this->client)($this->owner)->{$method}("/api/v1/transactions/{$out->id}{$path}", $data)->assertApiError(403, 'forbidden')->assertContract();
        expect($refused->getContent())->not->toContain('settlement')->not->toContain('It pays a due.');
    }
});

it('takes its files along when its account is hidden', function () {
    $id = Transactions::expense($this->workspace, $this->shared, as: $this->member)->id;
    $file = ($this->attach)($id, 'receipt.jpg');
    ($this->client)($this->owner)->getJson("/api/v1/attachments/{$file}")->assertOk();
    ($this->client)($this->member)->patchJson("/api/v1/accounts/{$this->shared->id}", ['visibility' => 'private'])->assertOk();

    ($this->client)($this->member)->getJson("/api/v1/transactions/{$id}")->assertOk()->assertJsonPath('data.attachments.0.id', $file);
    ($this->client)($this->owner)->getJson("/api/v1/transactions/{$id}")->assertApiError(404, 'not_found');
    ($this->client)($this->owner)->getJson("/api/v1/attachments/{$file}")->assertApiError(404, 'not_found');
    ($this->client)($this->owner)->deleteJson("/api/v1/attachments/{$file}")->assertApiError(404, 'not_found');
});

it('sends nothing to the private account of somebody else', function () {
    $body = fn (string $to) => ['from_account_id' => $this->shared->id, 'to_account_id' => $to, 'amount' => money(400)];
    $transfer = fn (string $to) => ($this->client)($this->owner)->postJson('/api/v1/transactions/transfer', $body($to))->assertValidationFailed(['to_account_id'])->assertContract()->json('error');
    expect($transfer($this->secret->id))->toBe($transfer('01jabcdefghjkmnpqrstvwxyz0'));

    // Nor later.
    [$out] = Transactions::transfer($this->workspace, $this->shared, ($this->account)('Bank'), 400);
    ($this->client)($this->owner)->patchJson("/api/v1/transactions/{$out->id}", ['to_account_id' => $this->secret->id])->assertValidationFailed(['to_account_id']);
    expect(balanceOf($this->secret))->toBe(1000000);
});

it('shows support what the member sees, and says who changed it', function () {
    $mine = Transactions::expense($this->workspace, $this->secret, 700, as: $this->member)->id;
    $theirs = Transactions::expense($this->workspace, Accounts::make($this->workspace, ['visibility' => 'private']))->id;
    $admin = asSuperAdmin();
    panel()->postJson('/api/v1/admin/impersonations', ['user_id' => $this->member->id, 'reason' => 'Ticket 4411: a balance is off'])->assertCreated();
    $support = fn () => panel()->withHeader('X-Workspace-Id', $this->workspace->id);

    expect($support()->getJson('/api/v1/transactions')->assertOk()->assertContract()->json('data.*.id'))->toBe([$mine]);
    $support()->getJson("/api/v1/transactions/{$theirs}")->assertApiError(404, 'not_found');
    $support()->patchJson("/api/v1/transactions/{$mine}", ['amount' => money(800)])->assertOk()->assertContract()->assertJsonPath('data.owner_user_id', $this->member->id);
    $new = $support()->postJson('/api/v1/transactions', ['type' => 'expense', 'account_id' => $this->secret->id, 'amount' => money(1)])->assertCreated()->assertJsonPath('data.created_by.id', $this->member->id)->json('data.id');
    foreach ([$mine, $new] as $id) {
        $entry = logOf($this->workspace, $id)->last();
        expect([$entry->user_id, $entry->private_to, $entry->impersonated_by])->toBe([$this->member->id, $this->member->id, $admin->id]);
    }
});
