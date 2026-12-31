<?php

use App\Modules\Assistant\Jobs\AnswerMessageJob;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/WorkHelpers.php';

beforeEach(function () {
    $this->travelTo('2026-12-31 12:00:00');
    working($this);
    $this->draft = fn (array $data = []): array => made($this, 'invoices', ['contact_id' => $this->client['id'], 'items' => [['description' => 'Logo', 'unit_amount' => egp(100000)]], ...$data]);
    $this->issued = fn (array $data = []): array => made($this, 'invoices/'.($this->draft)($data)['id'].'/issue', []);
    $this->nextNumber = fn (): int => read($this, 'invoice-settings')['next_number'];
    /** @return list<array{string, mixed}> */
    $this->list = fn (array $card): array => array_map(fn (array $row): array => [$row['label'], $row['value']], $card['rows']);
});

it('prepares a draft, saves nothing, and saves it on the tap', function () {
    $action = proposed($this, 'save_invoice', ['contact_id' => $this->client['id'], 'lines' => [['description' => 'Logo', 'price' => '1000'], ['description' => 'Cards', 'quantity' => 2, 'price' => '150.50']], 'discount' => '1', 'due_on' => '2027-01-15', 'notes' => 'Thank you']);
    expect($action['card'])->toMatchArray(['title' => 'Draft invoice', 'summary' => 'Delta', 'amount' => egp(130000), 'note' => 'It is a draft: the client owes nothing for it yet.'])
        ->and(($this->list)($action['card']))->toBe([
            ['With', 'Delta'], ['Line', 'Logo'], ['Amount', egp(100000)], ['Line', 'Cards'], ['Quantity', '2'], ['Price', egp(15050)], ['Amount', egp(30100)],
            ['Discount', egp(100)], ['Due on', '2027-01-15'], ['Language of the invoice', 'English'], ['Notes', 'Thank you'],
        ])
        ->and(read($this, 'invoices'))->toBe([]);

    $link = confirm($this, $action['id'])->assertOk()->assertContract()->json('data.card.link');
    expect($link['type'])->toBe('invoice')->and(read($this, "invoices/{$link['id']}"))->toMatchArray(['status' => 'draft', 'number' => null, 'total' => egp(130000)])
        ->and(read($this, 'dues'))->toBe([]);
});

it('changes a draft and keeps the lines that stay', function () {
    $draft = ($this->draft)(['items' => [['description' => 'Logo', 'unit_amount' => egp(100000)], ['description' => 'Cards', 'quantity' => '3', 'unit_amount' => egp(1000)]]]);

    $change = proposed($this, 'save_invoice', ['invoice_id' => $draft['id'], 'lines' => [['keeps_line' => 2, 'price' => '20'], ['description' => 'Print', 'price' => '40']], 'due_on' => '2027-02-01']);
    expect($change['card'])->toMatchArray(['title' => 'Change this draft invoice', 'amount' => egp(10000)])
        ->and(($this->list)($change['card']))->toBe([['Total', egp(10000)], ['Line', 'Cards'], ['Quantity', '3'], ['Price', egp(2000)], ['Amount', egp(6000)], ['Line', 'Print'], ['Amount', egp(4000)], ['Due on', '2027-02-01']])
        ->and(read($this, "invoices/{$draft['id']}")['total'])->toBe(egp(103000));
    confirm($this, $change['id'])->assertOk();
    expect(array_column(read($this, "invoices/{$draft['id']}")['items'], 'description'))->toBe(['Cards', 'Print']);

    foreach ([['lines' => [['keeps_line' => 1], ['keeps_line' => 2]]], ['lines' => [['keeps_line' => 3]]], ['lines' => [['unbilled_time' => true, 'description' => 'Hours']]]] as $input) {
        expect(toldClaude($this, 'save_invoice', ['invoice_id' => $draft['id'], ...$input])['code'])->toBe('invalid_input');
    }
});

it('makes an invoice of stages', function () {
    $project = projectFor($this);
    $stage = made($this, "projects/{$project['id']}/milestones", ['title' => 'Design', 'amount' => egp(500000)]);

    $action = proposed($this, 'save_invoice', ['project_id' => $project['id'], 'lines' => [['description' => 'The design', 'stage_id' => $stage['id']]]]);
    expect(($this->list)($action['card']))->toBe([['With', 'Delta'], ['Project', 'Website'], ['Line', 'The design'], ['Stage', 'Design'], ['Amount', egp(500000)], ['Language of the invoice', 'English']]);
    $id = confirm($this, $action['id'])->assertOk()->json('data.card.link.id');
    expect(read($this, "invoices/{$id}")['items'][0]['milestone_id'])->toBe($stage['id']);
});

it('makes an invoice of time that is on none', function () {
    $project = projectFor($this, ['billing_type' => 'hourly', 'hourly_rate' => egp(50000)]);
    $work = fn (string $day, int $minutes, bool $billable = true): string => made($this, 'time-entries', ['project_id' => $project['id'], 'worked_on' => $day, 'minutes' => $minutes, 'billable' => $billable])['id'];
    [$november, $december] = [$work('2026-11-20', 60), $work('2026-12-20', 90)];
    $work('2026-12-21', 600, false);
    $line = ['description' => 'Work', 'unbilled_time' => true];

    $action = proposed($this, 'save_invoice', ['project_id' => $project['id'], 'lines' => [[...$line, 'worked_from' => '2026-12-01']]]);
    expect(array_slice(($this->list)($action['card']), 2, 4))->toBe([['Line', 'Work'], ['Hours', '1.50'], ['Price of an hour', egp(50000)], ['Amount', egp(75000)]]);
    $id = confirm($this, $action['id'])->assertOk()->json('data.card.link.id');
    $time = fn (): array => array_column(read($this, "invoices/{$id}")['items'], 'time_entry_ids');
    expect($time())->toBe([[$december]]);

    // The time that is on this draft already is not lost when its line is written anew.
    $all = proposed($this, 'save_invoice', ['invoice_id' => $id, 'lines' => [$line]]);
    expect($all['card']['amount'])->toBe(egp(125000));
    confirm($this, $all['id'])->assertOk();
    expect($time()[0])->toEqualCanonicalizing([$november, $december]);

    // By days, some of it goes, and a line that stays keeps what is on it.
    $less = proposed($this, 'save_invoice', ['invoice_id' => $id, 'lines' => [[...$line, 'worked_to' => '2026-11-30']]]);
    expect($less['card']['amount'])->toBe(egp(50000));
    confirm($this, $less['id'])->assertOk();
    $both = proposed($this, 'save_invoice', ['invoice_id' => $id, 'lines' => [['keeps_line' => 1], [...$line, 'description' => 'More']]]);
    confirm($this, $both['id'])->assertOk();
    expect($time())->toBe([[$november], [$december]]);

    expect(toldClaude($this, 'save_invoice', ['project_id' => $project['id'], 'lines' => [$line]])['message'])->toContain('no time on this project')
        // What the model reads has the number of entries, not their ids.
        ->and(toldClaude($this, 'list_invoices', ['invoice_id' => $id])['data']['items'][0])->toMatchArray(['line' => 1, 'time_entries' => 1])->not->toHaveKey('time_entry_ids');
});

it('takes more time than one page holds', function () {
    $project = projectFor($this, ['billing_type' => 'hourly', 'hourly_rate' => egp(6000)]);
    $first = made($this, 'time-entries', ['project_id' => $project['id'], 'minutes' => 1]);
    $copy = fn (int $count) => DB::insert("insert into time_entries (id, workspace_id, project_id, user_id, worked_on, minutes, is_billable, created_at, updated_at)
        select lpad(?::text || n::text, 26, '0'), workspace_id, project_id, user_id, worked_on, minutes, is_billable, created_at, updated_at from time_entries, generate_series(1, ?) n where id = ?", [$count, $count, $first['id']]);
    Tenants::within($this->workspace, fn () => $copy(119));
    $input = ['project_id' => $project['id'], 'lines' => [['description' => 'Work', 'unbilled_time' => true]]];
    expect(rows(proposed($this, 'save_invoice', $input)['card']))->toMatchArray(['Hours' => '2']);

    Tenants::within($this->workspace, fn () => $copy(900));
    expect(toldClaude($this, 'save_invoice', $input)['message'])->toContain('fewer days');
});

it('issues an invoice on the tap, without a gap in the numbers and without a mail', function () {
    Queue::fake()->except(AnswerMessageJob::class);
    Mail::fake();
    $action = proposed($this, 'save_invoice', ['contact_id' => $this->client['id'], 'lines' => [['description' => 'Logo', 'price' => '1000']], 'issue' => true]);
    expect($action['card'])->toMatchArray(['title' => 'Issue this invoice', 'summary' => 'INV-0001', 'amount' => egp(100000), 'note' => 'The client owes you this from now on. After this it can be cancelled, but not changed. No email is sent.'])
        ->and(rows($action['card']))->toMatchArray(['Invoice' => 'INV-0001', 'With' => 'Delta', 'Line' => 'Logo', 'Date' => '2026-12-31', 'Due on' => '2027-01-14'])
        ->and(read($this, 'invoices'))->toBe([])->and(read($this, 'dues'))->toBe([])->and(($this->nextNumber)())->toBe(1);

    // Another one is prepared after it and approved before it.
    $other = proposed($this, 'save_invoice', ['invoice_id' => ($this->draft)()['id'], 'issue' => true]);
    expect($other['card']['summary'])->toBe('INV-0001')->and(($this->nextNumber)())->toBe(1);
    confirm($this, $other['id'])->assertOk();
    expect(($this->nextNumber)())->toBe(2);

    // Its number is taken by now, so it is shown again with the next one.
    confirm($this, $action['id'])->assertApiError(409, 'assistant_action_changed');
    expect(($this->nextNumber)())->toBe(2)->and(read($this, 'invoices'))->toHaveCount(1);
    $id = confirm($this, $action['id'])->assertOk()->assertJsonPath('data.card.summary', 'INV-0002')->json('data.card.link.id');
    expect(read($this, "invoices/{$id}"))->toMatchArray(['number' => 'INV-0002', 'status' => 'sent', 'last_sent_at' => null])->and(read($this, 'dues'))->toHaveCount(2)->and(($this->nextNumber)())->toBe(3);

    Queue::assertNothingPushed();
    Mail::assertNothingOutgoing();
});

it('has no way to email an invoice', function () {
    $this->claude->says('Hello');
    say($this, 'Hi');
    $text = json_encode($this->claude->requests[0]['tools']);
    expect($text)->toContain('It cannot email an invoice')->and(array_filter(array_column($this->claude->requests[0]['tools'], 'name'), fn (string $name) => str_contains($name, 'send') || str_contains($name, 'mail')))->toBe([])
        ->and($this->claude->requests[0]['system'][0]['text'])->toContain('You cannot email an invoice');
});

it('notes that an invoice was paid, and says that it is an income', function () {
    $invoice = ($this->issued)();
    $part = proposed($this, 'pay_invoice', ['invoice_id' => $invoice['id'], 'account_id' => $this->cash->id, 'amount' => '400']);
    expect($part['card'])->toMatchArray(['title' => 'Payment received', 'summary' => 'INV-0001', 'amount' => egp(40000), 'sign' => 1, 'note' => 'This is also recorded as income in the account.'])
        ->and(rows($part['card']))->toBe(['From' => 'Delta', 'Invoice' => 'INV-0001', 'Into' => 'Cash', 'Date' => '2026-12-31', 'Status' => ['Waiting to be paid', 'Paid in part'], 'Still owed' => egp(60000)])
        ->and(transactionsOf($this))->toBe(0)->and(read($this, "invoices/{$invoice['id']}")['status'])->toBe('sent');
    confirm($this, $part['id'])->assertOk()->assertJsonPath('data.card.link', ['type' => 'invoice', 'id' => $invoice['id']]);

    $rest = proposed($this, 'pay_invoice', ['invoice_id' => $invoice['id'], 'account_id' => $this->cash->id]);
    expect(rows($rest['card']))->toMatchArray(['Status' => ['Paid in part', 'Paid']])->not->toHaveKey('Still owed');
    confirm($this, $rest['id'])->assertOk();
    expect(read($this, "invoices/{$invoice['id']}")['status'])->toBe('paid')->and(read($this, "accounts/{$this->cash->id}")['current_balance'])->toBe(egp(200000));
});

it('cancels an invoice, and deletes a draft', function () {
    $invoice = ($this->issued)();
    $cancel = proposed($this, 'cancel_invoice', ['invoice_id' => $invoice['id']]);
    expect($cancel['card'])->toMatchArray(['title' => 'Cancel this invoice?', 'is_danger' => true, 'amount' => egp(100000), 'note' => 'It is cancelled for good and keeps its number. What was on it can go on another invoice.'])
        ->and(rows($cancel['card']))->toBe(['Invoice' => 'INV-0001', 'With' => 'Delta', 'Date' => '2026-12-31'])
        ->and(read($this, "invoices/{$invoice['id']}")['status'])->toBe('sent');
    confirm($this, $cancel['id'])->assertOk();
    expect(read($this, "invoices/{$invoice['id']}"))->toMatchArray(['status' => 'void', 'number' => 'INV-0001']);

    $draft = ($this->draft)();
    $delete = proposed($this, 'delete_record', ['type' => 'invoice', 'id' => $draft['id']]);
    expect($delete['card'])->toMatchArray(['title' => 'Delete this draft invoice?', 'is_danger' => true, 'amount' => egp(100000)])->and(rows($delete['card']))->toBe(['With' => 'Delta', 'Line' => 'Logo']);
    confirm($this, $delete['id'])->assertOk();
    expect(read($this, 'invoices'))->toHaveCount(1)
        // An issued one is not deleted.
        ->and(toldClaude($this, 'delete_record', ['type' => 'invoice', 'id' => $invoice['id']])['code'])->toStartWith('invoice_');
});

it('tells Claude about invoices by status, client and what is late', function () {
    ($this->draft)();
    $late = ($this->issued)(['issued_on' => '2026-11-01', 'due_on' => '2026-11-15']);
    ($this->issued)();

    $overdue = toldClaude($this, 'list_invoices', ['status' => 'overdue', 'contact_id' => $this->client['id']]);
    expect(array_column($overdue['data'], 'id'))->toBe([$late['id']])->and($overdue['data'][0])->toMatchArray(['total' => '1000.00 EGP', 'remaining' => '1000.00 EGP', 'is_overdue' => true])
        ->and($overdue['meta']['totals']['overdue'])->toBe('1000.00 EGP')
        ->and(toldClaude($this, 'list_invoices', ['status' => 'unpaid'])['data'])->toHaveCount(2)
        ->and(toldClaude($this, 'list_invoices', ['from' => '2026-12-01', 'to' => '2026-12-31'])['data'])->toHaveCount(1);
});
