<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Categories\Models\Category;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    Carbon::setTestNow('2026-03-15 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    $this->account = Accounts::make($this->workspace, [], 10000);
    $this->bank = Accounts::make($this->workspace, ['type' => 'bank']);
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
    $this->bulk = fn (array $ids, string $action, array $with = [], $user = null) => ($this->client)($user)->postJson('/api/v1/transactions/bulk', ['ids' => $ids, 'action' => $action, ...$with]);
    $this->expense = fn (array $data = [], $as = null) => Transactions::expense($this->workspace, $this->account, 1000, $data, $as)->id;
    $this->statuses = fn (string ...$ids) => array_map(fn (string $id) => stored($this->workspace, $id)->status, $ids);
});

afterEach(fn () => Transactions::assertBalanced($this->workspace));

it('gives many a category, a contact and tags', function () {
    $category = categoryOf($this->workspace);
    $contact = contactOf($this->workspace);
    [$one, $two] = [tagOf($this->workspace, 'one'), tagOf($this->workspace, 'two')];
    $ids = [($this->expense)(['tag_ids' => [$one->id], 'lines' => [['note' => 'stays']]]), ($this->expense)()];

    // An id that is sent twice counts once.
    ($this->bulk)([...$ids, strtoupper($ids[0])], 'set_category', ['category_id' => $category->id])->assertOk()->assertContract()->assertJsonPath('data', ['action' => 'set_category', 'ids' => $ids]);
    ($this->bulk)($ids, 'set_contact', ['contact_id' => $contact->id])->assertOk()->assertContract();
    ($this->bulk)($ids, 'add_tags', ['tag_ids' => [$one->id, $two->id]])->assertOk()->assertContract();
    ($this->bulk)($ids, 'remove_tags', ['tag_ids' => [$one->id]])->assertOk()->assertContract();
    foreach (($this->client)()->getJson('/api/v1/transactions')->assertOk()->json('data') as $row) {
        expect($row['lines'][0]['category']['id'])->toBe($category->id)->and($row['contact']['id'])->toBe($contact->id)->and(array_column($row['tags'], 'name'))->toBe(['two']);
    }
    expect(stored($this->workspace, $ids[0])->lines[0]->note)->toBe('stays');
    ($this->bulk)($ids, 'set_category', ['category_id' => null])->assertOk()->assertContract();
    ($this->bulk)($ids, 'set_contact', ['contact_id' => null])->assertOk();
    expect(stored($this->workspace, $ids[1])->contact_id)->toBeNull()->and(stored($this->workspace, $ids[1])->lines[0]->category_id)->toBeNull();
});

it('takes many through the workflow, a transfer once whichever sides are named', function () {
    $ids = [($this->expense)(['status' => 'draft']), ($this->expense)(['status' => 'draft'])];
    [$out, $in] = array_map(fn ($side) => $side->id, Transactions::transfer($this->workspace, $this->account, $this->bank, 500, ['status' => 'draft']));
    ($this->bulk)([...$ids, $out, $in], 'submit')->assertOk()->assertContract();
    expect(($this->statuses)(...$ids, ...[$out, $in]))->toBe(array_fill(0, 4, 'pending'))->and(balanceOf($this->account))->toBe(10000);
    ($this->bulk)([...$ids, $in], 'post')->assertOk();
    expect(($this->statuses)(...$ids, ...[$out, $in]))->toBe(array_fill(0, 4, 'posted'))->and(balanceOf($this->account))->toBe(7500)->and(balanceOf($this->bank))->toBe(500);
    ($this->bulk)([$in, $out, $ids[0]], 'void', ['reason' => 'Twice'])->assertOk()->assertContract();
    expect(balanceOf($this->account))->toBe(9000)->and(stored($this->workspace, $out)->void_reason)->toBe('Twice');

    $drafts = [($this->expense)(['status' => 'draft']), ($this->expense)(['status' => 'draft'])];
    ($this->bulk)($drafts, 'delete')->assertOk()->assertContract();
    ($this->client)()->getJson("/api/v1/transactions/{$drafts[0]}")->assertStatus(404);
});

it('does all or nothing, and says why for each', function () {
    $income = categoryOf($this->workspace, 'Salary', Category::INCOME);
    $category = categoryOf($this->workspace);
    $good = ($this->expense)(['status' => 'draft']);
    $void = ($this->expense)();
    ($this->client)()->postJson("/api/v1/transactions/{$void}/void", ['reason' => 'x'])->assertOk();
    $posted = ($this->expense)();
    $planned = ($this->expense)(['status' => 'draft', 'occurred_on' => '2026-03-16']);
    $split = ($this->expense)(['lines' => [['amount' => Money::of(400, 'EGP')], ['amount' => Money::of(600, 'EGP')]]]);
    [$out] = Transactions::transfer($this->workspace, $this->account, $this->bank, 1);
    $codes = fn ($response): array => array_map(fn (array $error) => $error['code'], $response->assertApiError(422, 'bulk_refused')->assertContract()->json('error.details.errors'));

    expect($codes(($this->bulk)([$good, $void, $posted, $planned, '01jabcdefghjkmnpqrstvwxyz0'], 'post')))
        ->toBe([$void => 'transaction_is_void', $posted => 'transaction_wrong_status', $planned => 'validation_failed', '01jabcdefghjkmnpqrstvwxyz0' => 'not_found'])
        ->and(($this->statuses)($good, $planned))->toBe(['draft', 'draft'])
        ->and($codes(($this->bulk)([$good, $posted], 'delete')))->toBe([$posted => 'transaction_not_a_draft'])
        ->and($codes(($this->bulk)([$good, $split, $out->id], 'set_category', ['category_id' => $category->id])))->toBe([$split => 'transaction_is_split', $out->id => 'transfer_has_no_category'])
        ->and($codes(($this->bulk)([$good], 'set_category', ['category_id' => $income->id])))->toBe([$good => 'validation_failed'])
        ->and(stored($this->workspace, $good)->lines[0]->category_id)->toBeNull();
    // The balance after a post that was taken back is the old one, and the next request starts clean.
    $before = balanceOf($this->account);
    ($this->bulk)([$good, $void], 'post')->assertStatus(422);
    expect(balanceOf($this->account))->toBe($before);
});

it('asks for the rights on each one', function () {
    $member = Tenants::member($this->workspace);
    $mine = ($this->expense)([], $member);
    $theirs = ($this->expense)();
    expect(($this->bulk)([$mine, $theirs], 'void', ['reason' => 'x'], $member)->assertApiError(422, 'bulk_refused')->assertContract()->json('error.details.errors'))->toHaveKeys([$theirs])->not->toHaveKey($mine);
    ($this->bulk)([$mine], 'void', ['reason' => 'x'], $member)->assertOk();
    $viewer = Tenants::member($this->workspace, Role::VIEWER);
    expect(($this->bulk)([$theirs], 'add_tags', ['tag_ids' => [tagOf($this->workspace, 'x')->id]], $viewer)->assertApiError(422, 'bulk_refused')->json("error.details.errors.{$theirs}.code"))->toBe('forbidden');
    $other = Tenants::workspace();
    $elsewhere = Transactions::expense($other, Accounts::make($other))->id;
    expect(($this->bulk)([$elsewhere], 'void', ['reason' => 'x'])->assertApiError(422, 'bulk_refused')->json("error.details.errors.{$elsewhere}.code"))->toBe('not_found');
});

it('refuses a request that is wrong for all of them', function (array $body, string $field) {
    $id = ($this->expense)();
    ($this->client)()->postJson('/api/v1/transactions/bulk', ['ids' => [$id], ...$body])->assertValidationFailed([$field])->assertContract();
})->with([
    'no ids' => [['ids' => [], 'action' => 'post'], 'ids'],
    'an id that is none' => [['ids' => ['x'], 'action' => 'post'], 'ids.0'],
    'more than a hundred' => [['ids' => array_fill(0, 101, '01jabcdefghjkmnpqrstvwxyz0'), 'action' => 'post'], 'ids'],
    'an action' => [['action' => 'publish'], 'action'],
    'a category that is not said' => [['action' => 'set_category'], 'category_id'],
    'a category that is not there' => [['action' => 'set_category', 'category_id' => '01jabcdefghjkmnpqrstvwxyz0'], 'category_id'],
    'a contact that is not there' => [['action' => 'set_contact', 'contact_id' => '01jabcdefghjkmnpqrstvwxyz0'], 'contact_id'],
    'tags that are not there' => [['action' => 'add_tags', 'tag_ids' => ['01jabcdefghjkmnpqrstvwxyz0']], 'tag_ids'],
    'no tags' => [['action' => 'remove_tags', 'tag_ids' => []], 'tag_ids'],
    'no reason' => [['action' => 'void'], 'reason'],
    'a reason for nothing' => [['action' => 'post', 'reason' => 'x'], 'reason'],
]);

it('asks the database little for each one', function (string $action, array $with, int $most, int $mostForTransfer) {
    array_walk_recursive($with, function (mixed &$value): void {
        $value = $value instanceof Closure ? $value->call($this) : $value;
    });
    $count = function (Closure $make, int $many) use ($action, $with): int {
        $ids = array_map(fn () => $make()->id, range(1, $many));
        DB::flushQueryLog();
        DB::enableQueryLog();
        ($this->bulk)($ids, $action, $with)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $expense = fn () => Transactions::expense($this->workspace, $this->account, 10, ['status' => 'draft']);
    $transfer = fn () => Transactions::transfer($this->workspace, $this->account, $this->bank, 10, ['status' => 'draft'])[0];

    // What the first request reads once, such as the settings of the modules, says nothing about a row.
    $count($expense, 1);

    expect(($count($expense, 12) - $count($expense, 2)) / 10)->toBeLessThanOrEqual($most)
        ->and(($count($transfer, 12) - $count($transfer, 2)) / 10)->toBeLessThanOrEqual($mostForTransfer);
})->with([
    // Among them for each row: the change, its entry in the log, and what the change names newly. Then what the modules that
    // use transactions ask under its lock, by an index: five holds, Contacts whether a changed row pays a due, and CreditCards
    // whether money came onto a card. With a status that changes, Zakat asks whether it is a payment.
    ['post', [], 10, 13],
    ['submit', [], 8, 11],
    ['set_contact', ['contact_id' => fn () => contactOf($this->workspace)->id], 9, 12],
    ['add_tags', ['tag_ids' => [fn () => tagOf($this->workspace, 'x')->id]], 11, 17],
]);

it('stops at the largest number of tags', function () {
    $tags = array_map(fn (int $n) => tagOf($this->workspace, "t{$n}")->id, range(1, 21));
    $id = ($this->expense)(['tag_ids' => array_slice($tags, 0, 20)]);
    expect(($this->bulk)([$id], 'add_tags', ['tag_ids' => [$tags[20]]])->assertApiError(422, 'bulk_refused')->assertContract()->json("error.details.errors.{$id}.code"))->toBe('validation_failed');
});
