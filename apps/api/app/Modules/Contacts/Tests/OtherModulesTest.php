<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Contacts\Actions\CancelModuleDue;
use App\Modules\Contacts\Actions\ChangeModuleDue;
use App\Modules\Contacts\Actions\ChangeSettledAmount;
use App\Modules\Contacts\Actions\CreateModuleDue;
use App\Modules\Contacts\Actions\ReopenModuleDue;
use App\Modules\Contacts\Events\DueSettled;
use App\Modules\Contacts\Events\DueSettledAmountChanged;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Support\ContactUsage;
use App\Modules\Contacts\Support\DueHolds;
use App\Modules\Contacts\Support\DueMovement;
use App\Modules\Contacts\Support\EntryContacts;
use App\Modules\Contacts\Support\PrivateMoney;
use App\Modules\Contacts\Support\UpcomingDues;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/Helpers.php';

// What the modules of later packages do with contacts and dues. A contact stands in for the record that made a due: it
// is a tenant model with an alias in the morph map.
beforeEach(function () {
    $this->workspace = Tenants::workspace(null, ['base_currency' => 'EGP']);
    $this->contact = contactOf($this->workspace);
    $this->origin = contactOf($this->workspace, 'Stands in for an invoice');
    $this->client = fn () => Tenants::as($this, $this->workspace->owner, $this->workspace);
    $this->in = fn (Closure $callback) => Tenants::within($this->workspace, $callback, as: $this->workspace->owner);
    $this->invoice = fn (int $amount = 10000, ?string $dueOn = null): Due => ($this->in)(fn () => app(CreateModuleDue::class)->handle(
        Due::INVOICE, $this->origin, $this->contact->id, Due::RECEIVABLE, 'Invoice 7', Money::of($amount, 'EGP'), $dueOn,
    ));
    $this->settle = fn (Due $due, int $amount, string $currency = 'EGP') => ($this->in)(fn () => app(ChangeSettledAmount::class)->handle($due, Money::of($amount, $currency)));
    $this->refused = fn (int $status, string $code) => fn (ApiException $e) => expect([$e->status, $e->errorCode])->toBe([$status, $code]);
});

it('makes, changes, cancels and reopens the due of a record', function () {
    $due = ($this->invoice)();
    expect($due->status)->toBe('open')->and($due->created_by)->toBe($this->workspace->owner_id)
        ->and(($this->in)(fn () => Due::query()->ofOrigin($this->origin)->sole()->id))->toBe($due->id);
    ($this->client)()->getJson("/api/v1/dues/{$due->id}")->assertOk()->assertContract()
        ->assertJsonPath('data.origin', ['type' => 'contact', 'id' => $this->origin->id])->assertJsonPath('data.kind', 'invoice')
        ->assertJsonPath('data.can', ['update' => false, 'cancel' => false, 'delete' => false, 'settle' => true]);

    $changed = ($this->in)(fn () => app(ChangeModuleDue::class)->handle($due, ['amount' => Money::of(12000, 'USD'), 'due_on' => '2027-01-31', 'title' => 'Invoice 7b']));
    expect($changed->amount->toArray())->toBe(['amount' => 12000, 'currency' => 'USD'])->and($changed->due_on)->toBe('2027-01-31');

    $cancel = fn () => ($this->in)(fn () => app(CancelModuleDue::class)->handle($due));
    $reopen = fn () => ($this->in)(fn () => app(ReopenModuleDue::class)->handle($due));
    expect($cancel()->status)->toBe('cancelled')->and($cancel()->status)->toBe('cancelled')->and($reopen()->status)->toBe('open');
    ($this->settle)($due, 1, 'USD');
    // Reopening does not touch what is paid.
    expect($reopen()->status)->toBe('partial')->and($cancel)->toThrow(($this->refused)(409, 'due_has_payments'));
});

it('leaves the due of a record to its module', function () {
    $due = ($this->invoice)();

    foreach ([['title' => 'X'], ['notes' => 'X'], ['is_cancelled' => true], ['amount' => ['amount' => 1, 'currency' => 'EGP']]] as $data) {
        ($this->client)()->patchJson("/api/v1/dues/{$due->id}", $data)->assertApiError(409, 'due_has_origin')->assertContract()->assertJsonPath('error.details.origin_type', 'contact');
    }
    ($this->client)()->deleteJson("/api/v1/dues/{$due->id}")->assertApiError(409, 'due_has_origin')->assertContract();

    // Files are the member's business: a vendor bill has its paper.
    Storage::fake('local');
    ($this->client)()->post('/api/v1/attachments', [
        'file' => UploadedFile::fake()->createWithContent('bill.pdf', "%PDF-1.4\nbill"), 'attachable_type' => 'due', 'attachable_id' => $due->id, 'kind' => 'invoice',
    ], ['Accept' => 'application/json'])->assertCreated();
});

it('lets members change and delete a loan and a bill that have no record of their own', function (string $kind) {
    $due = ($this->in)(fn () => app(CreateModuleDue::class)->handle($kind, null, $this->contact->id, Due::PAYABLE, 'From Ahmed', Money::of(100, 'EGP')));

    ($this->client)()->patchJson("/api/v1/dues/{$due->id}", ['title' => 'Of Ahmed'])->assertOk()->assertContract()->assertJsonPath('data.kind', $kind)->assertJsonPath('data.can.update', true);
    ($this->client)()->deleteJson("/api/v1/dues/{$due->id}")->assertNoContent();
})->with(['loan', 'vendor_bill']);

it('does not delete a due that a module needs, and says what it says', function () {
    $make = fn (string $title): string => ($this->client)()->postJson('/api/v1/dues', dueData($this->contact, data: ['title' => $title]))->assertJsonPath('data.can.delete', true)->json('data.id');
    [$held, $free] = [$make('Held'), $make('Free')];
    app(DueHolds::class)->register('fake_ledger', fn (array $dues): array => array_fill_keys(array_intersect(array_column($dues, 'id'), [$held]), 'Cancel the bill.'));
    app(DueHolds::class)->register('fake_projects', fn (array $dues): array => []);

    $list = ($this->client)()->getJson('/api/v1/dues')->assertOk()->assertContract()->json('data');
    expect(array_column(array_column($list, 'can', 'id'), 'delete'))->toBe([true, false]);
    ($this->client)()->deleteJson("/api/v1/dues/{$held}")->assertApiError(409, 'due_in_use')->assertContract()
        ->assertJsonPath('error.message', 'Cancel the bill.')->assertJsonPath('error.details', ['module' => 'fake_ledger']);
    ($this->client)()->getJson("/api/v1/dues/{$held}")->assertOk()->assertJsonPath('data.can', ['update' => true, 'cancel' => true, 'delete' => false, 'settle' => true]);
    ($this->client)()->deleteJson("/api/v1/dues/{$free}")->assertNoContent();
});

it('tells the module that made the due about every payment, in the same transaction', function () {
    $due = ($this->invoice)(10000);
    $seen = [];
    Event::listen(DueSettledAmountChanged::class, function (DueSettledAmountChanged $event) use (&$seen) {
        $seen[] = [$event->due->origin_id, $event->due->status, $event->due->settled->amount];
        if ($event->due->settled->amount === 7000) {
            throw new RuntimeException('Not with me');
        }
    });

    ($this->settle)($due, 4000);
    ($this->settle)($due, 6000);
    ($this->settle)($due, -5000);
    ($this->in)(fn () => app(ChangeModuleDue::class)->handle($due, ['title' => 'Another title']));
    expect($seen)->toBe([[$due->origin_id, 'partial', 4000], [$due->origin_id, 'settled', 10000], [$due->origin_id, 'partial', 5000]])
        ->and(fn () => ($this->settle)($due, 2000))->toThrow(RuntimeException::class, 'Not with me');
    expect(($this->in)(fn () => $due->refresh()->settled->amount))->toBe(5000);
});

it('refuses a due no module makes', function (string $kind, bool $withOrigin, string $direction) {
    expect(fn () => ($this->in)(fn () => app(CreateModuleDue::class)->handle($kind, $withOrigin ? $this->origin : null, $this->contact->id, $direction, 'X', Money::of(1, 'EGP'))))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'kind other' => ['other', true, 'payable'],
    'an unknown kind' => ['gift', true, 'payable'],
    'the wrong way' => ['invoice', true, 'payable'],
    'without its record' => ['invoice', false, 'receivable'],
]);

it('takes an archived contact for a record that has it already, and no unknown one', function () {
    $archived = contactOf($this->workspace, 'Old client', ['is_archived' => true]);
    $make = fn (string $contactId) => ($this->in)(fn () => app(CreateModuleDue::class)->handle(Due::MILESTONE, $this->origin, $contactId, Due::RECEIVABLE, str_repeat('t', 200), Money::of(1, 'EGP')));

    expect(mb_strlen($make($archived->id)->title))->toBe(150)
        ->and(fn () => $make(contactOf(Tenants::workspace())->id))->toThrow(($this->refused)(422, 'validation_failed'));
});

it('follows what is settled, both ways', function () {
    $due = ($this->invoice)(10000);
    $settled = [];
    Event::listen(DueSettled::class, function (DueSettled $event) use (&$settled) {
        $settled[] = $event->dueId;
    });

    expect(($this->settle)($due, 4000)->status)->toBe('partial')->and($settled)->toBe([])
        ->and(($this->settle)($due, 6000)->status)->toBe('settled')->and($settled)->toBe([$due->id])
        ->and(($this->settle)($due, -1)->status)->toBe('partial')
        ->and(($this->settle)($due, -9999)->status)->toBe('open')
        ->and(($this->settle)($due, 10000)->status)->toBe('settled')->and($settled)->toHaveCount(2);
});

it('refuses to settle what is not owed', function () {
    $due = ($this->invoice)(10000);
    ($this->settle)($due, 4000);

    expect(fn () => ($this->settle)($due, 6001))->toThrow(function (ApiException $e) {
        expect([$e->status, $e->errorCode])->toBe([409, 'due_over_settled'])->and($e->details['remaining'])->toBe(['amount' => 6000, 'currency' => 'EGP']);
    })
        ->and(fn () => ($this->settle)($due, PHP_INT_MAX))->toThrow(($this->refused)(409, 'due_over_settled'))
        ->and(fn () => ($this->settle)($due, 6000, 'USD'))->toThrow(($this->refused)(422, 'due_currency_mismatch'))
        ->and(fn () => ($this->settle)($due, 0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ($this->settle)($due, -4001))->toThrow(InvalidArgumentException::class);
    expect(($this->in)(fn () => $due->refresh()->settled->amount))->toBe(4000);

    $cancelled = ($this->invoice)();
    ($this->in)(fn () => app(CancelModuleDue::class)->handle($cancelled));
    expect(fn () => ($this->settle)($cancelled, 1))->toThrow(($this->refused)(409, 'due_cancelled'));
});

it('does not settle a due of another workspace', function () {
    $due = ($this->invoice)();

    expect(fn () => Tenants::within(Tenants::workspace(), fn () => app(ChangeSettledAmount::class)->handle($due, Money::of(1, 'EGP'))))
        ->toThrow(ModelNotFoundException::class);
});

it('gives the forecast and the calendar what is still to move', function () {
    $late = ($this->invoice)(10000, '2026-12-01');
    ($this->settle)($late, 4000);
    $last = ($this->invoice)(500, '2026-12-31')->id;
    ($this->invoice)(600, '2027-01-01');
    ($this->invoice)(700);
    ($this->settle)(($this->invoice)(800, '2026-12-10'), 800);
    $cancelled = ($this->invoice)(900, '2026-12-10');
    ($this->in)(fn () => app(CancelModuleDue::class)->handle($cancelled));
    $bill = ($this->client)()->postJson('/api/v1/dues', dueData($this->contact, 250, 'USD', ['direction' => 'payable', 'title' => 'Rent', 'due_on' => '2026-12-15']))->json('data.id');
    $movements = fn (?string $from, string $to) => ($this->in)(fn () => array_map(fn (DueMovement $m) => [$m->on, $m->amount->amount, $m->amount->currency], app(UpcomingDues::class)->between($from, $to)));

    expect($movements(null, '2026-12-31'))->toBe([['2026-12-01', 6000, 'EGP'], ['2026-12-15', -250, 'USD'], ['2026-12-31', 500, 'EGP']])
        ->and($movements('2026-12-15', '2026-12-15'))->toBe([['2026-12-15', -250, 'USD']])
        ->and($movements('2028-01-01', '2028-12-31'))->toBe([])
        ->and(Tenants::within(Tenants::workspace(), fn () => app(UpcomingDues::class)->between(null, '2030-01-01')))->toBe([]);
    $rent = ($this->in)(fn () => app(UpcomingDues::class)->between('2026-12-15', '2026-12-15'))[0];
    expect([$rent->dueId, $rent->direction, $rent->kind, $rent->title, $rent->contactId, $rent->contactName])->toBe([$bill, 'payable', 'other', 'Rent', $this->contact->id, 'Ahmed']);

    // What waits is a transaction already: whoever adds up both would count it twice.
    $account = Accounts::make($this->workspace, ['currency' => 'EGP']);
    $wait = fn (string $status, array $data) => ($this->client)()->postJson("/api/v1/dues/{$last}/settle", ['account_id' => $account->id, 'status' => $status, ...$data])->assertCreated();
    $wait('draft', ['amount' => ['amount' => 200, 'currency' => 'EGP']]);
    expect($movements('2026-12-31', '2026-12-31'))->toBe([['2026-12-31', 300, 'EGP']]);
    $wait('pending', []);
    expect($movements('2026-12-31', '2026-12-31'))->toBe([]);
});

it('keeps a contact that has dues, whatever became of them', function () {
    $id = ($this->client)()->postJson('/api/v1/dues', dueData($this->contact))->json('data.id');
    ($this->client)()->patchJson("/api/v1/dues/{$id}", ['is_cancelled' => true])->assertOk();
    $delete = fn () => ($this->client)()->deleteJson("/api/v1/contacts/{$this->contact->id}");

    $delete()->assertApiError(409, 'contact_in_use')->assertContract();
    // What the client is told to do instead works.
    ($this->client)()->patchJson("/api/v1/contacts/{$this->contact->id}", ['is_archived' => true])->assertOk();
    ($this->client)()->deleteJson("/api/v1/dues/{$id}")->assertNoContent();
    $delete()->assertNoContent();
});

it('asks the modules whether a contact is in use before it is deleted', function () {
    $asked = [];
    app(ContactUsage::class)->register('fake_ledger', function (string $id) use (&$asked): bool {
        $asked[] = [$id, app(WorkspaceContext::class)->id()];

        return $id === $this->contact->id;
    });
    app(ContactUsage::class)->register('fake_projects', fn (string $id): bool => false);

    ($this->client)()->deleteJson("/api/v1/contacts/{$this->contact->id}")->assertApiError(409, 'contact_in_use')->assertContract();
    ($this->client)()->deleteJson("/api/v1/contacts/{$this->origin->id}")->assertNoContent();
    expect($asked)->toBe([[$this->contact->id, $this->workspace->id], [$this->origin->id, $this->workspace->id]]);
});

it('resolves the contacts of a row, several at once', function () {
    $archived = contactOf($this->workspace, 'Old', ['is_archived' => true]);
    $theirs = contactOf(Tenants::workspace());
    $many = fn (array $ids, array $current = []) => ($this->in)(fn () => DB::transaction(fn () => app(EntryContacts::class)->many($ids, $current)));

    $found = $many(['a' => $this->contact->id, 'b' => strtoupper($this->contact->id), 'c' => $archived->id], [$archived->id]);
    expect(array_map(fn (Contact $contact) => $contact->id, $found))->toBe(['a' => $this->contact->id, 'b' => $this->contact->id, 'c' => $archived->id]);

    expect(fn () => $many(['a' => $this->contact->id, 'b' => $archived->id, 'c' => $theirs->id, 'd' => 'x']))
        ->toThrow(fn (ApiException $e) => expect($e->details['fields'])->toBe([
            'b' => [__('contacts::errors.contact_is_archived')], 'c' => [__('contacts::errors.contact_unknown')], 'd' => [__('contacts::errors.contact_unknown')],
        ]));
});

it('names nobody in the log of a due whose money moved in a private account', function () {
    $due = ($this->in)(fn () => app(CreateModuleDue::class)->handle(Due::LOAN, null, $this->contact->id, Due::RECEIVABLE, 'x', Money::of(100, 'EGP')));
    $other = ($this->in)(fn () => app(CreateModuleDue::class)->handle(Due::LOAN, null, $this->contact->id, Due::RECEIVABLE, 'y', Money::of(100, 'EGP')));
    app(PrivateMoney::class)->register(Due::LOAN, fn (Due $asked): bool => $asked->id === $due->id);
    foreach ([$due, $other] as $one) {
        ($this->client)()->patchJson("/api/v1/dues/{$one->id}", ['title' => 'z'])->assertOk();
        ($this->client)()->deleteJson("/api/v1/dues/{$one->id}")->assertNoContent();
    }
    $of = fn (Due $one) => ($this->in)(fn () => ActivityLog::query()->where('subject_id', $one->id)->whereIn('action', ['due.updated', 'due.deleted'])->orderBy('id')->pluck('user_id')->all());
    expect($of($due))->toBe([null, null])->and($of($other))->toBe([$this->workspace->owner_id, $this->workspace->owner_id]);
});
