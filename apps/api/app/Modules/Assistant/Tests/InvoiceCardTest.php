<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Assistant\Jobs\AnswerMessageJob;
use App\Modules\Invoicing\Jobs\SendInvoiceMail;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Process\PendingProcess;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\Mailer\SentMessage;

require_once __DIR__.'/WorkHelpers.php';

/**
 * Counts what is mailed and queued, with a PDF that needs no Typst.
 *
 * @return array{Closure(): array{int, int}, Closure(): list<string>} what counts for the limits of the member and of the workspace, and whom mails went to
 */
function mailbox(object $test): array
{
    Process::fake(function (PendingProcess $process) {
        file_put_contents("{$process->path}/out.pdf", '%PDF-1.7');

        return Process::result();
    });
    $test->mailJobs = 0;
    Queue::before(function (JobProcessing $event) use ($test): void {
        $test->mailJobs += $event->job->resolveName() === SendInvoiceMail::class ? 1 : 0;
    });

    return [
        fn (): array => array_map(fn (string $key): int => (int) RateLimiter::attempts("invoice-mails:{$key}"), ["user:{$test->owner->id}", "workspace:{$test->workspace->id}"]),
        fn (): array => Mail::mailer()->getSymfonyTransport()->messages()->map(fn (SentMessage $message): string => $message->getOriginalMessage()->getTo()[0]->getAddress())->all(),
    ];
}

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

it('gives Claude of an invoice what an answer needs, and nobody\'s address or bank', function () {
    mailbox($this);
    api($this)->patchJson('/api/v1/invoice-settings', ['address' => '5 Nile Street', 'payment_details' => 'IBAN EG380019000500000000263180002'])->assertOk();
    api($this)->patchJson("/api/v1/contacts/{$this->client['id']}", ['phone' => '01001234567'])->assertOk();
    $id = made($this, 'invoices', ['contact_id' => $this->client['id'], 'notes' => 'Thank you', 'items' => [['description' => 'Logo', 'unit_amount' => egp(5000)]]])['id'];
    made($this, "invoices/{$id}/send", ['to' => 'boss@delta.example']);
    made($this, "invoices/{$id}/pay", ['account_id' => $this->cash->id, 'amount' => egp(2000)]);
    expect(json_encode(read($this, "invoices/{$id}")))->toContain('EG380019')->toContain('5 Nile Street')->toContain('01001234567')->toContain('pay@delta.example')->toContain('boss@delta.example');

    $told = toldClaude($this, 'list_invoices', ['invoice_id' => $id])['data'];

    expect($told)->toMatchArray(['number' => 'INV-0001', 'contact' => ['id' => $this->client['id'], 'name' => 'Delta'], 'total' => '50.00 EGP', 'remaining' => '30.00 EGP', 'notes' => 'Thank you'])
        ->and($told['items'][0])->toMatchArray(['description' => 'Logo', 'amount' => '50.00 EGP'])->and($told['payments'][0])->toMatchArray(['amount' => '20.00 EGP'])
        ->and($told)->toHaveKey('last_sent_at')->not->toHaveKeys(['from', 'to', 'last_sent_to'])
        ->and(json_encode($this->claude->requests))->not->toContain('EG380019')->not->toContain('Nile Street')->not->toContain('0100123')->not->toContain('delta.example');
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
    expect($action['card'])->toMatchArray(['title' => 'Issue this invoice', 'button' => 'Issue', 'done' => 'Issued', 'summary' => 'INV-0001', 'amount' => egp(100000), 'note' => 'The client owes you this from now on. After this it can be cancelled, but not changed. No email is sent.'])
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

it('emails an issued invoice on the tap, once, and nothing before it', function () {
    [$count, $sent] = mailbox($this);
    config(['invoicing.mails_per_hour' => 1]);
    $invoice = ($this->issued)();
    $input = ['invoice_id' => $invoice['id']];
    // Which mail to an address is the last: a card that is only prepared must not make an older one look replaced.
    $mailedTo = fn (): ?array => Tenants::within($this->workspace, fn () => Invoice::query()->findOrFail($invoice['id'])->mailed_to);

    // As often as they like: a card costs none of the mails of the hour.
    proposed($this, 'send_invoice', $input);
    $action = proposed($this, 'send_invoice', [...$input, 'to' => 'boss@delta.example', 'message' => 'As agreed.']);
    expect($action['card'])->toMatchArray(['title' => 'Email this invoice', 'summary' => 'INV-0001', 'amount' => egp(100000), 'is_danger' => false, 'note' => 'An email cannot be taken back.', 'button' => 'Send', 'done' => 'Sent'])
        ->and(rows($action['card']))->toBe(['Emailed to' => 'boss@delta.example', 'Message' => 'As agreed.', 'Invoice' => 'INV-0001', 'With' => 'Delta', 'Date' => '2026-12-31', 'Due on' => '2027-01-14'])
        ->and($sent())->toBe([])->and($this->mailJobs)->toBe(0)->and($count())->toBe([0, 0])
        ->and(read($this, "invoices/{$invoice['id']}"))->toMatchArray(['last_sent_at' => null, 'sent_count' => 0])->and($mailedTo())->toBeNull();

    confirm($this, $action['id'])->assertOk()->assertContract()->assertJsonPath('data.card.link', ['type' => 'invoice', 'id' => $invoice['id']]);
    confirm($this, $action['id'])->assertOk();
    expect($sent())->toBe(['boss@delta.example'])->and($this->mailJobs)->toBe(1)->and($count())->toBe([1, 1])
        ->and(read($this, "invoices/{$invoice['id']}"))->toMatchArray(['last_sent_to' => 'boss@delta.example', 'sent_count' => 1])->and($mailedTo())->toBe(['boss@delta.example' => 1]);

    // The limit is that of the API.
    expect(toldClaude($this, 'send_invoice', $input)['code'])->toBe('rate_limited')->and($count())->toBe([1, 1]);
});

it('issues a draft by emailing it, and asks again when its number is another one', function () {
    [$count, $sent] = mailbox($this);
    $draft = ($this->draft)();
    $action = proposed($this, 'send_invoice', ['invoice_id' => $draft['id']]);
    expect($action['card'])->toMatchArray(['summary' => 'INV-0001', 'amount' => egp(100000), 'note' => 'This also issues the invoice: the client owes you this from now on, and it can be cancelled, but not changed. An email cannot be taken back.'])
        ->and(rows($action['card']))->toBe(['Emailed to' => 'pay@delta.example', 'Invoice' => 'INV-0001', 'With' => 'Delta', 'Line' => 'Logo', 'Amount' => egp(100000), 'Date' => '2026-12-31', 'Due on' => '2027-01-14', 'Language of the invoice' => 'English'])
        ->and(read($this, "invoices/{$draft['id']}")['status'])->toBe('draft')->and(read($this, 'dues'))->toBe([])->and(($this->nextNumber)())->toBe(1);

    ($this->issued)();
    confirm($this, $action['id'])->assertApiError(409, 'assistant_action_changed');
    expect($sent())->toBe([])->and($this->mailJobs)->toBe(0)->and($count())->toBe([0, 0])->and(($this->nextNumber)())->toBe(2);

    // Somebody else used up the mails meanwhile: the card stays for later.
    config(['invoicing.mails_per_day' => 0]);
    confirm($this, $action['id'])->assertApiError(503, 'service_unavailable');
    expect(actionStatus($this, $action['id']))->toBe('proposed')->and($count())->toBe([0, 0]);
    config(['invoicing.mails_per_day' => 30]);

    confirm($this, $action['id'])->assertOk()->assertJsonPath('data.card.summary', 'INV-0002');
    expect($sent())->toBe(['pay@delta.example'])->and($this->mailJobs)->toBe(1)->and($count())->toBe([1, 1])
        ->and(read($this, "invoices/{$draft['id']}"))->toMatchArray(['status' => 'sent', 'number' => 'INV-0002', 'sent_count' => 1]);
});

it('emails nothing that the API refuses', function () {
    [$count, $sent] = mailbox($this);
    $nowhere = ($this->draft)(['contact_id' => made($this, 'contacts', ['name' => 'No mail', 'is_client' => true])['id']]);
    $cancelled = ($this->issued)();
    made($this, "invoices/{$cancelled['id']}/void", []);
    expect(toldClaude($this, 'send_invoice', ['invoice_id' => $nowhere['id']])['details']['fields'])->toHaveKey('to')
        ->and(toldClaude($this, 'send_invoice', ['invoice_id' => $cancelled['id']])['code'])->toBe('invoice_is_void');
    $this->owner->forceFill(['email_verified_at' => null])->save();
    expect(toldClaude($this, 'send_invoice', ['invoice_id' => $nowhere['id'], 'to' => 'a@b.example'])['code'])->toBe('email_not_verified')
        ->and($sent())->toBe([])->and($count())->toBe([0, 0]);

    // Asked again on the tap.
    $this->owner->forceFill(['email_verified_at' => now()])->save();
    $action = proposed($this, 'send_invoice', ['invoice_id' => ($this->issued)()['id']]);
    $this->owner->forceFill(['email_verified_at' => null])->save();
    confirm($this, $action['id'])->assertApiError(409, 'assistant_action_failed')->assertContract();
    expect($sent())->toBe([])->and($count())->toBe([0, 0]);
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

it('says what others see of a payment into a private account', function () {
    $mine = Accounts::make($this->workspace, ['name' => 'Mine', 'currency' => 'EGP', 'visibility' => 'private'], as: $this->owner);
    $part = proposed($this, 'pay_invoice', ['invoice_id' => ($this->issued)()['id'], 'account_id' => $mine->id]);
    expect(rows($part['card'])['Who sees it'])->toContain('but not the account');
});

it('says that paying what is owed for an invoice pays the invoice', function () {
    $invoice = ($this->issued)();
    $part = proposed($this, 'settle_due', ['due_id' => $invoice['due_id'], 'account_id' => $this->cash->id, 'amount' => '400']);
    expect(rows($part['card']))->toMatchArray(['Status of the invoice' => ['Waiting to be paid', 'Paid in part'], 'Still owed' => egp(60000)]);
    confirm($this, $part['id'])->assertOk();

    $rest = proposed($this, 'settle_due', ['due_id' => $invoice['due_id'], 'account_id' => $this->cash->id]);
    expect(rows($rest['card']))->toMatchArray(['Status of the invoice' => ['Paid in part', 'Paid']]);
    confirm($this, $rest['id'])->assertOk();
    expect(read($this, "invoices/{$invoice['id']}")['status'])->toBe('paid');
});

it('shows which stages are owed again after an invoice is cancelled', function () {
    $project = projectFor($this);
    $stage = fn (string $title, int $amount): array => made($this, "projects/{$project['id']}/milestones", ['title' => $title, 'amount' => egp($amount)]);
    [$owed, $planned] = [$stage('Design', 50000), $stage('Build', 70000)];
    foreach ([$owed, $stage('Not on it', 100)] as $one) {
        made($this, "projects/{$project['id']}/milestones/{$one['id']}/due", []);
    }
    $draft = made($this, 'invoices', ['project_id' => $project['id'], 'items' => array_map(fn (array $one): array => ['description' => 'Work', 'milestone_id' => $one['id']], [$owed, $planned])]);
    $invoice = made($this, "invoices/{$draft['id']}/issue", []);

    $cancel = proposed($this, 'cancel_invoice', ['invoice_id' => $invoice['id']]);
    expect($cancel['card'])->toMatchArray(['amount' => egp(120000), 'button' => 'Cancel the invoice', 'done' => 'Cancelled'])
        ->and(($this->list)($cancel['card']))->toBe([['Invoice', 'INV-0001'], ['With', 'Delta'], ['Project', 'Website'], ['Date', '2026-12-31'], ['Stage', 'Design'], ['Owed again', egp(50000)]]);
    confirm($this, $cancel['id'])->assertOk();
    expect(array_column(read($this, "projects/{$project['id']}")['milestones'], 'status', 'title'))->toBe(['Design' => 'due', 'Build' => 'planned', 'Not on it' => 'due']);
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
