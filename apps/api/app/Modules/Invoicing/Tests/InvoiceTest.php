<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Categories\Actions\SaveTag;
use App\Modules\Categories\Models\Category;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    Carbon::setTestNow('2026-12-20 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'name' => 'Omar freelance', 'locale' => 'en']);
    Features::enable($this->workspace, 'projects', 'invoicing');
    $this->contact = contactOf($this->workspace, 'Nile Coffee', ['email' => 'pay@nile.example', 'phone' => '+201001234567', 'is_client' => true]);
    $this->project = projectOf($this->workspace, $this->contact);
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
    $this->items = [['description' => "Website design\nSecond payment", 'unit_amount' => money(10000)], ['description' => 'Extra hours', 'quantity' => '2.5', 'unit_amount' => money(333)]];
});

afterEach(function () {
    assertBillingAddsUp($this->workspace);
    Transactions::assertBalanced($this->workspace);
});

it('goes from a draft to paid', function () {
    $draft = ($this->client)()->postJson('/api/v1/invoices', ['project_id' => strtoupper($this->project->id), 'items' => $this->items, 'discount' => money(833), 'language' => 'en'])->assertCreated()->assertContract()->json('data');
    $owner = $this->workspace->owner;
    expect($draft)->toBe([
        'id' => $draft['id'], 'number' => null, 'status' => 'draft', 'is_overdue' => false, 'contact' => ['id' => $this->contact->id, 'name' => 'Nile Coffee'], 'project' => ['id' => $this->project->id, 'name' => 'Website'],
        'currency' => 'EGP', 'subtotal' => money(10833), 'discount' => money(833), 'total' => money(10000), 'paid' => money(0), 'waiting' => money(0), 'remaining' => money(0),
        'issued_on' => null, 'due_on' => null, 'language' => 'en', 'last_sent_at' => null, 'notes' => null,
        'items' => [
            ['description' => "Website design\nSecond payment", 'quantity' => '1', 'unit_amount' => money(10000), 'amount' => money(10000), 'milestone_id' => null, 'time_entry_ids' => []],
            ['description' => 'Extra hours', 'quantity' => '2.50', 'unit_amount' => money(333), 'amount' => money(833), 'milestone_id' => null, 'time_entry_ids' => []],
        ],
        'from' => ['name' => 'Omar freelance', 'tagline' => null, 'address' => null, 'payment_details' => null], 'to' => ['name' => 'Nile Coffee', 'email' => 'pay@nile.example', 'phone' => '+201001234567'],
        'payments' => [], 'due_id' => null, 'issued_at' => null, 'last_sent_to' => null, 'sent_count' => 0, 'created_by' => ['id' => $owner->id, 'name' => $owner->name],
        'can' => ['update' => true, 'delete' => true, 'issue' => true, 'send' => true, 'pay' => false, 'void' => false], 'created_at' => '2026-12-20T10:00:00Z',
    ]);
    $url = "/api/v1/invoices/{$draft['id']}";
    ($this->client)()->getJson($url)->assertOk()->assertContract()->assertJsonPath('data', $draft);
    ($this->client)()->postJson("{$url}/void")->assertApiError(409, 'invoice_is_draft')->assertContract();
    $account = Accounts::make($this->workspace);
    ($this->client)()->postJson("{$url}/pay", ['account_id' => $account->id])->assertApiError(409, 'invoice_is_draft')->assertContract();

    $issued = ($this->client)()->postJson("{$url}/issue")->assertOk()->assertContract()->json('data');
    expect($issued)->toMatchArray(['number' => 'INV-0001', 'status' => 'sent', 'issued_on' => '2026-12-20', 'due_on' => '2027-01-03', 'remaining' => money(10000), 'issued_at' => '2026-12-20T10:00:00Z', 'last_sent_at' => null,
        'can' => ['update' => false, 'delete' => false, 'issue' => false, 'send' => true, 'pay' => true, 'void' => true]]);
    ($this->client)()->getJson("/api/v1/dues/{$issued['due_id']}")->assertOk()->assertJsonPath('data.kind', 'invoice')->assertJsonPath('data.direction', 'receivable')->assertJsonPath('data.title', 'Invoice INV-0001')->assertJsonPath('data.amount', money(10000))
        ->assertJsonPath('data.due_on', '2027-01-03')->assertJsonPath('data.project_id', $this->project->id)->assertJsonPath('data.contact.id', $this->contact->id)->assertJsonPath('data.origin', ['type' => 'invoice', 'id' => $draft['id']]);
    foreach (['patchJson' => [$url, ['notes' => 'x']], 'deleteJson' => [$url], 'postJson' => ["{$url}/issue"]] as $method => $arguments) {
        ($this->client)()->{$method}(...$arguments)->assertApiError(409, 'invoice_not_draft')->assertContract();
    }

    $part = ($this->client)()->postJson("{$url}/pay", ['account_id' => $account->id, 'amount' => money(4000), 'occurred_on' => '2026-12-19'])->assertCreated()->assertContract()
        ->assertJsonPath('data.status', 'partial')->assertJsonPath('data.paid', money(4000))->assertJsonPath('data.remaining', money(6000))->assertJsonPath('data.can.void', false);
    expect($part->json('meta.payment_id'))->toBe($part->json('data.payments.0.id'))->and(balanceOf($account))->toBe(4000);
    ($this->client)()->postJson("{$url}/void")->assertApiError(409, 'due_has_payments')->assertContract();
    ($this->client)()->postJson("{$url}/pay", ['account_id' => $account->id, 'amount' => money(6001)])->assertApiError(409, 'due_over_settled')->assertContract();

    // At its due it is paid as well. A draft of a transaction is waiting and not paid.
    $waiting = ($this->client)()->postJson("/api/v1/dues/{$issued['due_id']}/settle", ['account_id' => $account->id, 'status' => 'draft'])->assertCreated()->json('data.payments.1.transaction_id');
    ($this->client)()->getJson($url)->assertContract()->assertJsonPath('data.status', 'partial')->assertJsonPath('data.waiting', money(6000))->assertJsonPath('data.can.pay', false);
    ($this->client)()->postJson("/api/v1/transactions/{$waiting}/post")->assertOk();
    ($this->client)()->getJson($url)->assertContract()->assertJsonPath('data.status', 'paid')->assertJsonPath('data.remaining', money(0));

    // And back.
    ($this->client)()->postJson("/api/v1/transactions/{$waiting}/void", ['reason' => 'x'])->assertOk();
    ($this->client)()->getJson($url)->assertJsonPath('data.status', 'partial');
    ($this->client)()->postJson('/api/v1/transactions/'.$part->json('data.payments.0.transaction_id').'/void', ['reason' => 'x'])->assertOk();
    ($this->client)()->postJson("{$url}/void")->assertOk()->assertContract()->assertJsonPath('data.status', 'void')->assertJsonPath('data.number', 'INV-0001')->assertJsonPath('data.remaining', money(0))
        ->assertJsonPath('data.can', array_fill_keys(['update', 'delete', 'issue', 'send', 'pay', 'void'], false));
    ($this->client)()->postJson("{$url}/void")->assertApiError(409, 'invoice_is_void')->assertContract();
    ($this->client)()->postJson("{$url}/pay", ['account_id' => $account->id])->assertApiError(409, 'invoice_is_void')->assertContract();
    ($this->client)()->deleteJson($url)->assertApiError(409, 'invoice_not_draft');

    $log = logOf($this->workspace, $draft['id']);
    expect($log->pluck('action')->countBy()->all())->toBe(['invoice.created' => 1, 'invoice.issued' => 1, 'invoice.updated' => 4, 'invoice.voided' => 1])
        ->and($log->where('action', 'invoice.updated')->pluck('user_id')->unique()->all())->toBe([null])->and($log->toJson())->not->toContain('nile.example')->not->toContain('Nile Coffee');
});

it('changes and deletes a draft', function () {
    $url = '/api/v1/invoices/'.invoiceOf($this->workspace, ['project_id' => $this->project->id])->id;
    ($this->client)()->patchJson($url, ['number' => 'A 7', 'issued_on' => '2026-12-01', 'due_on' => '2026-12-01', 'language' => 'en', 'notes' => "Thanks\nOmar", 'discount' => money(10000)])->assertOk()->assertContract()
        ->assertJsonPath('data.number', 'A 7')->assertJsonPath('data.total', money(0))->assertJsonPath('data.notes', "Thanks\nOmar");
    ($this->client)()->postJson("{$url}/issue")->assertApiError(422, 'invoice_total_zero')->assertContract();
    ($this->client)()->patchJson($url, ['items' => $this->items])->assertOk()->assertJsonPath('data.total', money(833))->assertJsonPath('data.discount', money(10000))->assertJsonPath('data.items.1.quantity', '2.50');
    ($this->client)()->patchJson($url, ['items' => [['description' => 'x', 'unit_amount' => money(1)]]])->assertValidationFailed(['discount'])->assertContract();
    ($this->client)()->patchJson($url, ['discount' => null, 'number' => null, 'issued_on' => null])->assertOk()->assertJsonPath('data.discount', money(0))->assertJsonPath('data.number', null);
    ($this->client)()->patchJson($url, [])->assertOk();

    // The client and the currency come with the project, and the items stand on both.
    $other = contactOf($this->workspace, 'Delta', ['is_client' => true]);
    $dollars = projectOf($this->workspace, $other, ['currency' => 'USD']);
    ($this->client)()->patchJson($url, ['project_id' => $dollars->id])->assertValidationFailed(['items'])->assertContract();
    ($this->client)()->patchJson($url, ['contact_id' => $other->id])->assertValidationFailed(['contact_id'])->assertContract();
    ($this->client)()->patchJson($url, ['currency' => 'USD'])->assertValidationFailed(['currency'])->assertContract();
    ($this->client)()->patchJson($url, ['project_id' => $dollars->id, 'items' => [['description' => 'x', 'unit_amount' => money(5, 'USD')]]])->assertOk()->assertContract()
        ->assertJsonPath('data.contact.id', $other->id)->assertJsonPath('data.total', money(5, 'USD'));
    ($this->client)()->patchJson($url, ['project_id' => null, 'contact_id' => $this->contact->id, 'items' => [['description' => 'x', 'unit_amount' => money(5, 'USD')]]])->assertOk()->assertJsonPath('data.project', null)->assertJsonPath('data.currency', 'USD');

    $id = basename($url);
    $log = logOf($this->workspace, $id);
    expect($log->pluck('action')->countBy()->all())->toBe(['invoice.created' => 1, 'invoice.updated' => 5])->and($log->toJson())->not->toContain('Thanks')->toContain('also_changed');
    ($this->client)()->deleteJson($url)->assertNoContent()->assertContract();
    ($this->client)()->getJson($url)->assertApiError(404, 'not_found')->assertContract();
});

it('asks for the discount again in another currency', function () {
    $url = '/api/v1/invoices/'.invoiceOf($this->workspace, ['contact_id' => $this->contact->id, 'discount' => Money::of(100, 'EGP')])->id;
    $yen = ['currency' => 'JPY', 'items' => [['description' => 'x', 'unit_amount' => money(500, 'JPY')]]];
    ($this->client)()->patchJson($url, $yen)->assertValidationFailed(['discount'])->assertContract();
    ($this->client)()->patchJson($url, [...$yen, 'project_id' => projectOf($this->workspace, $this->contact, ['currency' => 'JPY'])->id])->assertValidationFailed(['discount']);
    ($this->client)()->patchJson($url, [...$yen, 'discount' => money(50, 'JPY')])->assertOk()->assertContract()->assertJsonPath('data.total', money(450, 'JPY'));
    // The same currency, sent along, changes nothing about it.
    ($this->client)()->patchJson($url, $yen)->assertOk()->assertJsonPath('data.discount', money(50, 'JPY'));
    ($this->client)()->patchJson($url, ['currency' => 'EGP', 'items' => $this->items, 'discount' => null])->assertOk()->assertJsonPath('data.total', money(10833));
});

it('refuses bad input', function (array $data, string $field) {
    ($this->client)()->postJson('/api/v1/invoices', ['contact_id' => $this->contact->id, 'items' => $this->items, ...$data])->assertValidationFailed([$field])->assertContract();
    ($this->client)()->patchJson('/api/v1/invoices/'.invoiceOf($this->workspace, ['contact_id' => $this->contact->id])->id, $data)->assertValidationFailed([$field])->assertContract();
})->with(function () {
    $item = fn (array $data): array => ['items' => [['description' => 'x', 'unit_amount' => ['amount' => 100, 'currency' => 'EGP'], ...$data]]];

    return [
        'no client' => [['contact_id' => ''], 'contact_id'],
        'a client that is not there' => [['contact_id' => '01j00000000000000000000000'], 'contact_id'],
        'a project that is not there' => [['project_id' => '01j00000000000000000000000'], 'project_id'],
        'an unknown currency' => [['currency' => 'XXQ'], 'currency'],
        'an unknown language' => [['language' => 'fr'], 'language'],
        'a long number' => [['number' => str_repeat('1', 33)], 'number'],
        'a number of two lines' => [['number' => "1\n2"], 'number'],
        'a day that is none' => [['issued_on' => '2026-02-30'], 'issued_on'],
        'to pay before it is asked for' => [['issued_on' => '2026-12-20', 'due_on' => '2026-12-19'], 'due_on'],
        'long notes' => [['notes' => str_repeat('x', 1001)], 'notes'],
        'a discount above the sum' => [['discount' => ['amount' => 99999999, 'currency' => 'EGP']], 'discount'],
        'a discount below zero' => [['discount' => ['amount' => -1, 'currency' => 'EGP']], 'discount'],
        'a discount in another currency' => [['discount' => ['amount' => 1, 'currency' => 'USD']], 'discount'],
        'no items' => [['items' => []], 'items'],
        'too many items' => [['items' => array_fill(0, 101, $item([])['items'][0])], 'items'],
        'no description' => [$item(['description' => '']), 'items.0.description'],
        'three lines' => [$item(['description' => "a\nb\nc"]), 'items.0.description'],
        'a long description' => [$item(['description' => str_repeat('x', 501)]), 'items.0.description'],
        'no quantity' => [$item(['quantity' => '0.00']), 'items.0.quantity'],
        'a quantity below zero' => [$item(['quantity' => '-1']), 'items.0.quantity'],
        'three decimals' => [$item(['quantity' => '1.005']), 'items.0.quantity'],
        'a quantity in words' => [$item(['quantity' => '1e3']), 'items.0.quantity'],
        'a quantity as a number' => [$item(['quantity' => 1.5]), 'items.0.quantity'],
        'no price' => [$item(['unit_amount' => null]), 'items.0.unit_amount'],
        'a price below zero' => [$item(['unit_amount' => ['amount' => -1, 'currency' => 'EGP']]), 'items.0.unit_amount'],
        'a price in another currency' => [$item(['unit_amount' => ['amount' => 1, 'currency' => 'USD']]), 'items.0.unit_amount'],
        'a price that is too much for so many' => [$item(['quantity' => '999999999', 'unit_amount' => ['amount' => 99999999, 'currency' => 'EGP']]), 'items.0.unit_amount'],
        'a sum that is too much' => [['items' => array_fill(0, 2, $item(['unit_amount' => ['amount' => 999_999_999_999_999, 'currency' => 'EGP']])['items'][0])], 'items'],
        'a milestone without a project' => [$item(['milestone_id' => '01j00000000000000000000000']), 'items.0.milestone_id'],
        'time without a project' => [$item(['time_entry_ids' => ['01j00000000000000000000000']]), 'items.0.time_entry_ids'],
        'time that is no id' => [$item(['time_entry_ids' => ['x']]), 'items.0.time_entry_ids'],
        'time that is a list in a list' => [$item(['time_entry_ids' => [['x']]]), 'items.0.time_entry_ids'],
    ];
});

it('calculates in every number of decimals', function (string $currency, string $quantity, int $unit, int $amount) {
    ($this->client)()->postJson('/api/v1/invoices', ['contact_id' => $this->contact->id, 'currency' => $currency, 'items' => [['description' => 'x', 'quantity' => $quantity, 'unit_amount' => money($unit, $currency)]]])
        ->assertCreated()->assertContract()->assertJsonPath('data.items.0.amount', money($amount, $currency))->assertJsonPath('data.total', money($amount, $currency));
})->with([
    'none' => ['JPY', '1.5', 333, 500], 'none, below half' => ['JPY', '0.01', 49, 0], 'two' => ['EGP', '0.33', 100, 33], 'two, half up' => ['EGP', '2.5', 333, 833], 'three' => ['KWD', '12.25', 1001, 12262], 'large' => ['EGP', '999999.99', 99999999, 99999998000000],
]);

it('lists invoices with their totals', function () {
    Rates::feed('2026-12-19', ['EGP' => '50']);
    $delta = contactOf($this->workspace, 'مؤسسة الدلتا', ['is_client' => true]);
    $account = Accounts::make($this->workspace);
    $draft = invoiceOf($this->workspace, ['contact_id' => $delta->id, 'number' => 'Q-9'], 700);
    $late = invoiceOf($this->workspace, ['project_id' => $this->project->id, 'issued_on' => '2026-11-20', 'due_on' => '2026-12-19'], 10000, true);
    $open = invoiceOf($this->workspace, ['contact_id' => $delta->id, 'due_on' => '2026-12-20', 'currency' => 'USD'], 200, true);
    $paid = invoiceOf($this->workspace, ['contact_id' => $delta->id, 'due_on' => '2026-12-31'], 3000, true);
    $void = invoiceOf($this->workspace, ['contact_id' => $delta->id], 9900, true);
    ($this->client)()->postJson("/api/v1/invoices/{$void->id}/void")->assertOk();
    ($this->client)()->postJson("/api/v1/invoices/{$paid->id}/pay", ['account_id' => $account->id, 'occurred_on' => '2026-11-30'])->assertCreated();
    ($this->client)()->postJson("/api/v1/invoices/{$late->id}/pay", ['account_id' => $account->id, 'amount' => money(1000)])->assertCreated();
    ($this->client)()->postJson("/api/v1/invoices/{$late->id}/pay", ['account_id' => $account->id, 'amount' => money(500), 'status' => 'pending'])->assertCreated();

    $list = fn (array $filter = []) => ($this->client)()->getJson('/api/v1/invoices?'.http_build_query(['filter' => $filter]))->assertOk()->assertContract();
    $ids = fn (array $filter): array => $list($filter)->json('data.*.id');
    $all = $list();
    expect($all->json('data.*.id'))->toBe([$void->id, $paid->id, $open->id, $late->id, $draft->id])->and($all->json('data.0'))->not->toHaveKeys(['items', 'notes', 'payments', 'last_sent_to'])
        ->and($all->json('data.3'))->toMatchArray(['is_overdue' => true, 'paid' => money(1000), 'waiting' => money(500), 'remaining' => money(9000)])
        ->and($all->json('meta.totals'))->toBe(['billed' => money(23000), 'paid' => money(4000), 'open' => money(19000), 'overdue' => money(9000), 'paid_this_month' => money(1000), 'is_converted' => true, 'unconverted_currencies' => []])
        ->and($ids(['status' => 'draft']))->toBe([$draft->id])->and($ids(['status' => 'unpaid']))->toBe([$open->id, $late->id])->and($ids(['status' => 'overdue']))->toBe([$late->id])
        ->and($ids(['status' => 'void,overdue,paid']))->toBe([$void->id, $paid->id, $late->id])
        ->and($ids(['contact_id' => strtoupper($delta->id)]))->toBe([$void->id, $paid->id, $open->id, $draft->id])->and($ids(['project_id' => $this->project->id]))->toBe([$late->id])
        ->and($ids(['issued_on' => ['from' => '2026-12-01', 'to' => '2026-12-20']]))->toBe([$void->id, $paid->id, $open->id])
        ->and($ids(['search' => 'inv-0002']))->toBe([$open->id])->and($ids(['search' => 'الدلتا', 'status' => 'draft']))->toBe([$draft->id])->and($ids(['search' => '%']))->toBe([])
        ->and($list(['status' => 'overdue'])->json('meta.totals.open'))->toBe(money(9000));
    foreach (['status' => 'late', 'contact_id' => 'x', 'search' => str_repeat('x', 101)] as $field => $value) {
        ($this->client)()->getJson('/api/v1/invoices?'.http_build_query(['filter' => [$field => $value]]))->assertValidationFailed(["filter.{$field}"])->assertContract();
    }
    $first = ($this->client)()->getJson('/api/v1/invoices?limit=2')->assertContract();
    expect(($this->client)()->getJson('/api/v1/invoices?limit=2&cursor='.$first->json('meta.next_cursor'))->assertContract()->json('data.*.id'))->toBe([$open->id, $late->id]);

    $widget = ($this->client)()->getJson('/api/v1/dashboard')->assertOk()->json('widgets');
    $widget = array_column($widget, null, 'key')['invoices_unpaid'];
    expect(array_column($widget['data']['data'], 'id'))->toBe([$late->id, $open->id])->and($widget['data']['meta']['totals'])->toBe($all->json('meta.totals'));
});

it('lets each role do what it may', function () {
    $invoice = invoiceOf($this->workspace, ['contact_id' => $this->contact->id]);
    $url = "/api/v1/invoices/{$invoice->id}";
    $account = Accounts::make($this->workspace);
    $nothing = array_fill_keys(['update', 'delete', 'issue', 'send', 'pay', 'void'], false);
    $body = ['contact_id' => $this->contact->id, 'items' => $this->items];
    $changes = [['patchJson', $url, []], ['deleteJson', $url, []], ['postJson', "{$url}/issue", []], ['postJson', "{$url}/send", []], ['postJson', "{$url}/pay", ['account_id' => $account->id]], ['postJson', "{$url}/void", []]];

    $viewer = Tenants::member($this->workspace, Role::VIEWER);
    ($this->client)($viewer)->getJson($url)->assertOk()->assertContract()->assertJsonPath('data.can', $nothing);
    ($this->client)($viewer)->get("{$url}/pdf")->assertOk();
    foreach ([...$changes, ['postJson', '/api/v1/invoices', $body]] as [$method, $path, $data]) {
        ($this->client)($viewer)->{$method}($path, $data)->assertApiError(403, 'forbidden')->assertContract();
    }
    // Their own and no other's.
    $member = Tenants::member($this->workspace);
    foreach ($changes as [$method, $path, $data]) {
        ($this->client)($member)->{$method}($path, $data)->assertApiError(403, 'forbidden');
    }
    $own = ($this->client)($member)->postJson('/api/v1/invoices', $body)->assertCreated()->assertJsonPath('data.can.issue', true)->json('data.id');
    ($this->client)($member)->postJson("/api/v1/invoices/{$own}/issue")->assertOk();
    // Nothing of the module `contacts` is asked, but who notes money needs the right to.
    $clerk = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Clerk', ['invoicing.view', 'invoicing.update', 'invoicing.manage']));
    ($this->client)($clerk)->getJson("/api/v1/invoices/{$own}")->assertOk()->assertJsonPath('data.can.pay', false)->assertJsonPath('data.can.void', true);
    ($this->client)($clerk)->postJson("/api/v1/invoices/{$own}/pay", ['account_id' => $account->id])->assertApiError(403, 'forbidden')->assertContract();
    ($this->client)($clerk)->postJson("/api/v1/invoices/{$own}/void")->assertOk();

    $nobody = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Nobody', ['projects.view']));
    foreach (['/api/v1/invoices', $url, "{$url}/pdf", '/api/v1/invoice-settings'] as $path) {
        ($this->client)($nobody)->getJson($path)->assertApiError(403, 'forbidden')->assertContract();
    }
    Features::disable($this->workspace, 'invoicing');
    ($this->client)()->getJson('/api/v1/invoices')->assertApiError(403, 'module_disabled');
});

it('keeps workspaces apart', function () {
    $other = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    Features::enable($other, 'projects', 'invoicing');
    $theirs = invoiceOf($other, ['contact_id' => contactOf($other, 'Theirs')->id, 'number' => 'INV-0001']);
    $url = "/api/v1/invoices/{$theirs->id}";
    foreach ([['getJson', $url], ['getJson', "{$url}/pdf"], ['patchJson', $url], ['deleteJson', $url], ['postJson', "{$url}/issue"], ['postJson', "{$url}/send"], ['postJson', "{$url}/void"]] as [$method, $path]) {
        ($this->client)()->{$method}($path)->assertApiError(404, 'not_found')->assertContract();
    }
    ($this->client)()->postJson("{$url}/pay", ['account_id' => Accounts::make($this->workspace)->id])->assertApiError(404, 'not_found');
    ($this->client)()->getJson('/api/v1/invoices')->assertJsonCount(0, 'data');
    foreach (['contact_id' => $theirs->contact_id, 'project_id' => projectOf($other)->id] as $field => $id) {
        ($this->client)()->postJson('/api/v1/invoices', ['items' => $this->items, $field => $id])->assertValidationFailed([$field]);
    }
    // Paid from what is ours.
    $ours = '/api/v1/invoices/'.invoiceOf($this->workspace, ['contact_id' => $this->contact->id, 'number' => 'X'], isIssued: true)->id.'/pay';
    $foreign = [
        'account_id' => Accounts::make($other)->id,
        'category_id' => Tenants::within($other, fn () => Category::query()->where('kind', 'income')->firstOrFail()->id),
        'tag_ids' => [Tenants::within($other, fn () => app(SaveTag::class)->handle(null, 'Theirs'), as: $other->owner)->id],
    ];
    foreach ($foreign as $field => $value) {
        ($this->client)()->postJson($ours, ['account_id' => Accounts::make($this->workspace)->id, $field => $value])->assertStatus(422)->assertContract()->assertJsonStructure(['error' => ['details' => ['fields' => [$field]]]]);
    }
    // Numbers belong to each workspace.
    expect(invoiceOf($this->workspace, ['contact_id' => $this->contact->id], isIssued: true)->number)->toBe('INV-0001');
});

it('shows a payment from a private account without saying whose it is', function () {
    $member = Tenants::member($this->workspace, 'admin');
    $private = Accounts::make($this->workspace, ['visibility' => 'private'], as: $member);
    $invoice = invoiceOf($this->workspace, ['project_id' => $this->project->id], isIssued: true);
    ($this->client)($member)->postJson("/api/v1/invoices/{$invoice->id}/pay", ['account_id' => $private->id, 'amount' => money(4000)])->assertCreated()->assertContract()->assertJsonPath('data.payments.0.is_hidden', false);

    $seen = ($this->client)()->getJson("/api/v1/invoices/{$invoice->id}")->assertOk()->assertContract();
    expect($seen->json('data.status'))->toBe('partial')->and($seen->json('data.payments.0'))->toMatchArray(['amount' => money(4000), 'is_hidden' => true, 'transaction_id' => null, 'created_by' => null])
        ->and($seen->getContent())->not->toContain($private->id)->not->toContain($member->id);
    ($this->client)()->getJson("/api/v1/projects/{$this->project->id}")->assertContract()->assertJsonPath('data.amounts.paid', money(4000));
    ($this->client)()->getJson("/api/v1/projects/{$this->project->id}/profitability")->assertContract()->assertJsonPath('data.income', money(0));
    $log = logOf($this->workspace, $invoice->id)->where('action', 'invoice.updated');
    expect($log)->toHaveCount(1)->and($log->first()->user_id)->toBeNull();
});

it('keeps an invoice of a client who is archived', function () {
    $invoice = invoiceOf($this->workspace, ['contact_id' => $this->contact->id]);
    ($this->client)()->patchJson("/api/v1/contacts/{$this->contact->id}", ['is_archived' => true])->assertOk();
    ($this->client)()->deleteJson("/api/v1/contacts/{$this->contact->id}")->assertApiError(409, 'contact_in_use');
    ($this->client)()->patchJson("/api/v1/invoices/{$invoice->id}", ['notes' => 'x'])->assertOk();
    ($this->client)()->postJson('/api/v1/invoices', ['contact_id' => $this->contact->id, 'items' => $this->items])->assertStatus(422)->assertContract();
    ($this->client)()->postJson("/api/v1/invoices/{$invoice->id}/issue")->assertOk()->assertContract();
    expect(Invoice::STATUSES)->toContain($invoice->status);
});
