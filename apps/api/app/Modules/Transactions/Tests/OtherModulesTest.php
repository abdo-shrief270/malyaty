<?php

use App\Modules\Accounts\Support\AccountUsage;
use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Auth\Models\User;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Actions\CreateTransaction;
use App\Modules\Transactions\Actions\DeleteTransaction;
use App\Modules\Transactions\Actions\PostTransaction;
use App\Modules\Transactions\Actions\UpdateTransaction;
use App\Modules\Transactions\Actions\VoidTransaction;
use App\Modules\Transactions\Events\TransactionEffectChanged;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\EntryTransactions;
use App\Modules\Transactions\Support\Fingerprint;
use App\Modules\Transactions\Support\NotAMember;
use App\Modules\Transactions\Support\OnBehalfOf;
use App\Modules\Transactions\Support\TransactionBook;
use App\Modules\Transactions\Support\TransactionHold;
use App\Modules\Transactions\Support\TransactionHolds;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../../Projects/Tests/Helpers.php';

beforeEach(function () {
    Carbon::setTestNow('2026-03-15 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    $this->owner = $this->workspace->owner;
    $this->account = Accounts::make($this->workspace, [], 10000);
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->owner, $this->workspace);
    $this->in = fn (Closure $callback, $as = null) => Tenants::within($this->workspace, $callback, as: $as);
    $this->refused = fn (int $status, string $code) => fn (ApiException $e) => expect([$e->status, $e->errorCode])->toBe([$status, $code]);
    // `$allows` what may still be done with the ones in $this->held.
    $this->held = [];
    $this->hold = fn (string ...$allows) => app(TransactionHolds::class)->register('settlement', fn (array $ids): array => array_fill_keys(array_intersect($ids, $this->held), new TransactionHold('It pays a due.', $allows)));
});

afterEach(fn () => Transactions::assertBalanced($this->workspace));

it('records from a job, for nobody or for a member', function () {
    $data = fn ($account) => ['type' => 'expense', 'account_id' => $account->id, 'amount' => Money::of(100, 'EGP'), 'source' => 'scheduled', 'source_ref' => 'occurrence-1'];
    $create = fn ($account) => app(CreateTransaction::class)->handle($data($account));

    $nobody = ($this->in)(fn () => $create($this->account));
    expect([$nobody->created_by, $nobody->source, $nobody->source_ref, $nobody->visibility, $nobody->status])->toBe([null, 'scheduled', 'occurrence-1', 'workspace', 'posted']);
    ($this->client)()->getJson("/api/v1/transactions/{$nobody->id}")->assertOk()->assertContract()->assertJsonPath('data.created_by', null)->assertJsonPath('data.can.update', true);

    $member = Tenants::member($this->workspace);
    $secret = Accounts::make($this->workspace, ['visibility' => 'private'], as: $member);
    expect(fn () => ($this->in)(fn () => $create($secret)))->toThrow(($this->refused)(422, 'validation_failed'));
    $theirs = ($this->in)(fn () => app(OnBehalfOf::class)->run($member->id, fn () => $create($secret)));
    expect([$theirs->created_by, $theirs->owner_user_id, $theirs->visibility])->toBe([$member->id, $member->id, 'private'])
        ->and(logOf($this->workspace, $theirs->id)[0]->private_to)->toBe($member->id);
    // Nobody acts for somebody else in a request.
    expect(fn () => ($this->in)(fn () => app(OnBehalfOf::class)->run($member->id, fn () => null), $this->owner))->toThrow(LogicException::class);
    // A job can change what it may see, too.
    ($this->in)(fn () => app(VoidTransaction::class)->handle($nobody, 'Taken back'));
    expect(stored($this->workspace, $nobody)->status)->toBe('void');
});

it('records for active members only', function () {
    $run = fn (string $userId) => ($this->in)(fn () => app(OnBehalfOf::class)->run($userId, fn () => 'done'));
    $member = Tenants::member($this->workspace);
    expect($run($member->id))->toBe('done');

    ($this->in)(fn () => WorkspaceMember::query()->where('user_id', $member->id)->update(['status' => WorkspaceMember::SUSPENDED]));
    foreach ([$member->id, Tenants::workspace()->owner_id, '01jabcdefghjkmnpqrstvwxyz0'] as $nobody) {
        expect(fn () => $run($nobody))->toThrow(fn (NotAMember $e) => expect([$e->userId, $e->workspaceId])->toBe([$nobody, $this->workspace->id]));
    }
});

it('takes what only modules note, when it is made and later', function () {
    [$ulid, $other] = ['01jabcdefghjkmnpqrstvwxyz0', '01jabcdefghjkmnpqrstvwxyz1'];
    $update = fn (Transaction $transaction, array $data) => ($this->in)(fn () => app(UpdateTransaction::class)->handle($transaction, $data));
    $noted = fn (string $id) => array_values(stored($this->workspace, $id)->only(['scheduled_occurrence_id', 'expense_claim_id', 'meta']));
    $expense = Transactions::expense($this->workspace, $this->account);
    $update($expense, ['scheduled_occurrence_id' => $ulid, 'expense_claim_id' => $other, 'meta' => ['batch' => 7]]);
    expect($noted($expense->id))->toBe([$ulid, $other, ['batch' => 7]]);
    $update($expense, ['meta' => ['batch' => 8]]);
    expect($noted($expense->id))->toBe([$ulid, $other, ['batch' => 8]]);
    $update($expense, ['scheduled_occurrence_id' => null, 'expense_claim_id' => null, 'meta' => null]);
    expect($noted($expense->id))->toBe([null, null, []]);

    // Both sides of a transfer are the same thing.
    [$out, $in] = Transactions::transfer($this->workspace, $this->account, Accounts::make($this->workspace));
    $update($in, ['scheduled_occurrence_id' => $ulid]);
    expect([$noted($out->id)[0], $noted($in->id)[0]])->toBe([$ulid, $ulid]);

    foreach (['scheduled_occurrence_id' => $ulid, 'expense_claim_id' => $ulid, 'meta' => ['x' => 1]] as $field => $value) {
        // Of a client it is as unknown as any other word.
        ($this->client)()->patchJson("/api/v1/transactions/{$expense->id}", [$field => $value])->assertOk();
    }
    expect($noted($expense->id))->toBe([null, null, []]);
});

it('cuts the words of a job where the column ends', function () {
    $long = str_repeat('ق', 600);
    $expense = Transactions::expense($this->workspace, $this->account, data: ['description' => $long, 'lines' => [['note' => $long]]]);
    expect([mb_strlen(stored($this->workspace, $expense)->description), mb_strlen(stored($this->workspace, $expense)->lines[0]->note)])->toBe([500, 500]);
    ($this->in)(fn () => app(UpdateTransaction::class)->handle($expense, ['description' => 'x'.$long, 'lines' => [['id' => $expense->lines()->sole()->id, 'note' => 'x'.$long]]]));
    expect([mb_substr(stored($this->workspace, $expense)->description, 0, 2), mb_strlen(stored($this->workspace, $expense)->lines[0]->note)])->toBe(['xق', 500]);
    // A reference that is cut would point at something else.
    expect(fn () => Transactions::expense($this->workspace, $this->account, data: ['source_ref' => str_repeat('x', 256)]))->toThrow(InvalidArgumentException::class);
});

it('says why a transaction stays as it is', function () {
    ($this->hold)(TransactionHold::DETAILS);
    $category = categoryOf($this->workspace);
    $id = Transactions::expense($this->workspace, $this->account, 1000)->id;
    $this->held = [$id];
    $url = "/api/v1/transactions/{$id}";

    ($this->client)()->getJson($url)->assertOk()->assertContract()->assertJsonPath('data.in_use_by', ['module' => 'settlement', 'message' => 'It pays a due.'])
        ->assertJsonPath('data.can', ['update' => true, 'post' => false, 'submit' => false, 'void' => false, 'delete' => false]);
    foreach ([['amount' => money(1)], ['type' => 'income'], ['occurred_on' => '2026-03-01'], ['account_id' => Accounts::make($this->workspace)->id], ['amount' => money(1), 'description' => 'x'], ['lines' => [['amount' => money(500)], ['amount' => money(500)]]]] as $change) {
        ($this->client)()->patchJson($url, $change)->assertApiError(409, 'transaction_in_use')->assertContract()->assertJsonPath('error.details.module', 'settlement')->assertJsonPath('error.message', 'It pays a due.');
    }
    ($this->client)()->postJson("{$url}/void", ['reason' => 'x'])->assertApiError(409, 'transaction_in_use')->assertContract();
    // Words, tags and categories do not touch what the other module counts on.
    ($this->client)()->patchJson($url, ['description' => 'Dinner', 'contact_id' => contactOf($this->workspace)->id, 'amount' => money(1000), 'lines' => [['category_id' => $category->id]], 'tag_ids' => [tagOf($this->workspace, 'x')->id]])->assertOk()->assertContract();
    expect(($this->client)()->postJson('/api/v1/transactions/bulk', ['ids' => [$id], 'action' => 'void', 'reason' => 'x'])->assertApiError(422, 'bulk_refused')->json("error.details.errors.{$id}"))->toBe(['code' => 'transaction_in_use', 'message' => 'It pays a due.']);

    // The module itself goes past its own hold, not past that of another one.
    expect(fn () => ($this->in)(fn () => app(VoidTransaction::class)->handle(stored($this->workspace, $id), 'x', by: 'claims')))->toThrow(($this->refused)(409, 'transaction_in_use'));
    ($this->in)(fn () => app(VoidTransaction::class)->handle(stored($this->workspace, $id), 'Not paid', by: 'settlement'));
    expect(balanceOf($this->account))->toBe(10000);
});

it('holds everything when nothing is allowed, and both sides of a transfer', function () {
    ($this->hold)();
    [$out, $in] = Transactions::transfer($this->workspace, $this->account, Accounts::make($this->workspace), 100, ['status' => 'draft']);
    $this->held = [$in->id];
    ($this->client)()->getJson("/api/v1/transactions/{$out->id}")->assertJsonPath('data.can', ['update' => false, 'post' => false, 'submit' => false, 'void' => false, 'delete' => false])->assertJsonPath('data.in_use_by.module', 'settlement');
    ($this->client)()->getJson('/api/v1/transactions')->assertOk()->assertContract()->assertJsonPath('data.1.in_use_by.module', 'settlement');
    ($this->client)()->patchJson("/api/v1/transactions/{$out->id}", ['description' => 'x'])->assertApiError(409, 'transaction_in_use');
    ($this->client)()->patchJson("/api/v1/transactions/{$out->id}", ['tag_ids' => [tagOf($this->workspace, 'x')->id]])->assertApiError(409, 'transaction_in_use');
    ($this->client)()->postJson("/api/v1/transactions/{$out->id}/post")->assertApiError(409, 'transaction_in_use');
    ($this->client)()->postJson("/api/v1/transactions/{$out->id}/submit")->assertApiError(409, 'transaction_in_use');
    ($this->client)()->deleteJson("/api/v1/transactions/{$out->id}")->assertApiError(409, 'transaction_in_use')->assertContract();
    expect(($this->in)(fn () => $out->tags()->count()))->toBe(0);
    ($this->in)(fn () => app(DeleteTransaction::class)->handle($out, by: 'settlement'), $this->owner);
});

it('tells what counts before and after, inside the transaction, with the balance moved', function () {
    $seen = [];
    Event::listen(TransactionEffectChanged::class, function (TransactionEffectChanged $event) use (&$seen) {
        $seen[] = [$event->before?->change->amount, $event->after?->change->amount, $event->after?->lines[0]['category_id'] ?? null, balanceOf($this->account), DB::transactionLevel() > 1];
    });
    $category = categoryOf($this->workspace);
    $id = Transactions::expense($this->workspace, $this->account, 100, ['status' => 'draft'])->id;
    $post = fn (string $path, array $data = []) => ($this->client)()->postJson("/api/v1/transactions/{$id}/{$path}", $data)->assertOk();
    $patch = fn (array $data) => ($this->client)()->patchJson("/api/v1/transactions/{$id}", $data)->assertOk();
    $patch(['amount' => money(150)]);
    expect($seen)->toBe([]);
    $post('post');
    $patch(['amount' => money(200)]);
    $patch(['description' => 'x', 'tag_ids' => []]);
    $patch(['lines' => [['category_id' => $category->id]]]);
    $post('void', ['reason' => 'x']);
    expect($seen)->toBe([
        [null, -150, null, 9850, true], [-150, -200, null, 9800, true], [-200, -200, $category->id, 9800, true], [-200, null, null, 10000, true],
    ]);
});

it('takes everything back when a listener refuses', function () {
    Event::listen(TransactionEffectChanged::class, fn (TransactionEffectChanged $event) => throw ApiException::conflict('transaction_in_use', 'no', ['module' => 'x']));
    ($this->client)()->postJson('/api/v1/transactions', ['type' => 'expense', 'account_id' => $this->account->id, 'amount' => money(1)])->assertStatus(409);
    expect(balanceOf($this->account))->toBe(10000)->and(($this->client)()->getJson('/api/v1/transactions')->json('data'))->toBe([]);
});

it('does many changes as one', function () {
    $drafts = array_map(fn () => Transactions::expense($this->workspace, $this->account, 100, ['status' => 'draft']), range(1, 3));
    ($this->in)(fn () => app(TransactionBook::class)->together(function () use ($drafts) {
        foreach ($drafts as $draft) {
            app(PostTransaction::class)->handle($draft);
        }
    }), $this->owner);
    expect(balanceOf($this->account))->toBe(9700);

    // One that fails and is caught leaves the others and the balance right.
    ($this->in)(fn () => app(TransactionBook::class)->together(function () use ($drafts) {
        app(VoidTransaction::class)->handle($drafts[0], 'x');
        try {
            app(TransactionBook::class)->together(function () use ($drafts) {
                app(VoidTransaction::class)->handle($drafts[1], 'x');
                app(PostTransaction::class)->handle($drafts[2]);
            });
        } catch (ApiException) {
        }
    }), $this->owner);
    expect(balanceOf($this->account))->toBe(9800);
});

it('takes a project while the module is on, and finds its transactions', function () {
    Features::enable($this->workspace, 'projects');
    $known = projectOf($this->workspace)->id;
    $body = fn (string $id) => ['type' => 'expense', 'account_id' => $this->account->id, 'amount' => money(1), 'lines' => [['project_id' => $id]]];
    $id = ($this->client)()->postJson('/api/v1/transactions', $body($known))->assertCreated()->assertContract()->assertJsonPath('data.lines.0.project_id', $known)->json('data.id');
    ($this->client)()->postJson('/api/v1/transactions', $body('01jabcdefghjkmnpqrstvwxyz1'))->assertValidationFailed(['lines.0.project_id'])->assertContract();
    Transactions::expense($this->workspace, $this->account);
    $hidden = Accounts::make($this->workspace, ['visibility' => 'private'], as: $member = Tenants::member($this->workspace));
    $private = Transactions::expense($this->workspace, $hidden, data: ['lines' => [['project_id' => $known, 'amount' => Money::of(400, 'EGP')], ['project_id' => $known, 'amount' => Money::of(600, 'EGP')]]], as: $member)->id;
    $found = fn (User $user, string $project) => ($this->client)($user)->getJson('/api/v1/transactions?filter[project_id]='.strtoupper($project))->assertOk()->assertContract()->json('data.*.id');
    expect($found($this->owner, $known))->toBe([$id])->and($found($member, $known))->toBe([$private, $id])->and($found($this->owner, '01jabcdefghjkmnpqrstvwxyz1'))->toBe([]);
    ($this->client)()->getJson('/api/v1/transactions?filter[project_id]=x')->assertValidationFailed(['filter.project_id'])->assertContract();

    // What it has it keeps, whatever became of the project.
    Features::disable($this->workspace, 'projects');
    ($this->client)()->patchJson("/api/v1/transactions/{$id}", ['amount' => money(5)])->assertOk()->assertJsonPath('data.lines.0.project_id', $known);
});

it('finds a transaction for a row that points at it, if the member sees it', function () {
    $member = Tenants::member($this->workspace);
    $mine = Transactions::expense($this->workspace, $this->account)->id;
    $secret = Transactions::expense($this->workspace, Accounts::make($this->workspace, ['visibility' => 'private'], as: $member), as: $member)->id;
    $one = fn (string $id) => ($this->in)(fn () => DB::transaction(fn () => app(EntryTransactions::class)->one($id)->id), $this->owner);
    expect($one(strtoupper($mine)))->toBe($mine);
    foreach ([$secret, 'x', '01jabcdefghjkmnpqrstvwxyz0'] as $id) {
        expect(fn () => $one($id))->toThrow(fn (ApiException $e) => expect(array_keys($e->details['fields']))->toBe(['transaction_id']));
    }
});

it('keeps an account, a contact and a category that it uses', function () {
    $contact = contactOf($this->workspace);
    $category = categoryOf($this->workspace);
    $id = Transactions::expense($this->workspace, $this->account, data: ['status' => 'draft', 'contact_id' => $contact->id, 'lines' => [['category_id' => $category->id]]])->id;
    // Also a deleted draft: its row is still there and points at them.
    foreach ([fn () => null, fn () => ($this->client)()->deleteJson("/api/v1/transactions/{$id}")->assertNoContent()] as $step) {
        $step();
        ($this->client)()->deleteJson("/api/v1/accounts/{$this->account->id}")->assertApiError(409, 'account_in_use');
        ($this->client)()->deleteJson("/api/v1/contacts/{$contact->id}")->assertApiError(409, 'contact_in_use');
        ($this->client)()->deleteJson("/api/v1/categories/{$category->id}")->assertApiError(409, 'category_in_use');
    }
    ($this->client)()->patchJson("/api/v1/accounts/{$this->account->id}", ['currency' => 'USD', 'opening_balance' => money(1, 'USD')])->assertStatus(409);
    // Posted for nothing in sum: only the rows say that it is used.
    expect(($this->in)(fn () => app(AccountUsage::class)->isUsed($this->account->refresh())))->toBeTrue();
});

it('carries files', function () {
    Storage::fake();
    $id = Transactions::expense($this->workspace, $this->account)->id;
    $member = Tenants::member($this->workspace);
    $secret = Transactions::expense($this->workspace, Accounts::make($this->workspace, ['visibility' => 'private'], as: $member), as: $member)->id;
    $upload = fn (string $to) => ($this->client)()->post('/api/v1/attachments', ['file' => UploadedFile::fake()->image('receipt.jpg'), 'attachable_type' => 'transaction', 'attachable_id' => $to, 'kind' => 'receipt'], ['Accept' => 'application/json']);
    $upload($id)->assertCreated();
    ($this->client)()->getJson("/api/v1/transactions/{$id}")->assertOk()->assertContract()->assertJsonCount(1, 'data.attachments')->assertJsonPath('data.attachments.0.original_name', 'receipt.jpg');
    expect($upload($secret)->status())->toBeIn([404, 422]);
});

it('gives imports the fingerprint of a candidate', function () {
    $transaction = Transactions::expense($this->workspace, $this->account, 4500, ['description' => 'قهوة ١', 'occurred_on' => '2026-03-01']);
    expect(Fingerprint::of(strtoupper($this->account->id), '2026-03-01', Money::of(-4500, 'EGP'), ' قهوه 1 '))->toBe($transaction->fingerprint)
        ->and(Fingerprint::of($this->account->id, '2026-03-01', Money::of(4500, 'EGP'), 'قهوة ١'))->not->toBe($transaction->fingerprint)
        ->and(Fingerprint::of($this->account->id, '2026-03-02', Money::of(-4500, 'EGP'), 'قهوة ١'))->not->toBe($transaction->fingerprint);
});

it('is in the capabilities', function () {
    $capabilities = ($this->client)()->getJson('/api/v1/me/capabilities')->assertOk()->assertContract()->json();
    expect(array_column($capabilities['nav'], 'key'))->toContain('transactions')
        ->and(array_column($capabilities['widgets'], 'key'))->toContain('recent_transactions')
        ->and($capabilities['quick_actions'])->toContain('transaction.expense', 'transaction.income', 'transaction.transfer');
});
