<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Invoicing\Events\InvoicePaid;
use App\Modules\Invoicing\Events\InvoiceSent;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    // In Cairo it is the next day already.
    Carbon::setTestNow('2026-12-20 22:30:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo', 'locale' => 'ar', 'name' => 'مكتب عمر']);
    Features::enable($this->workspace, 'projects', 'invoicing');
    $this->contact = contactOf($this->workspace, 'Nile Coffee', ['email' => 'old@nile.example']);
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
    $this->issue = fn (array $data = []) => ($this->client)()->postJson('/api/v1/invoices/'.invoiceOf($this->workspace, ['contact_id' => $this->contact->id, ...$data])->id.'/issue');
});

afterEach(fn () => assertBillingAddsUp($this->workspace));

it('takes numbers without a gap', function () {
    expect(($this->issue)()->json('data.number'))->toBe('INV-0001');
    // Neither a draft that is deleted nor one that is refused takes one.
    ($this->client)()->deleteJson('/api/v1/invoices/'.invoiceOf($this->workspace, ['contact_id' => $this->contact->id])->id)->assertNoContent();
    ($this->issue)(['due_on' => '2026-12-01'])->assertValidationFailed(['due_on'])->assertContract();
    expect(($this->issue)()->json('data.number'))->toBe('INV-0002')
        // The next one, typed, moves the counter; any other does not, and is skipped when its turn comes.
        ->and(($this->issue)(['number' => 'INV-0003'])->json('data.number'))->toBe('INV-0003')->and(($this->issue)(['number' => 'INV-0005'])->json('data.number'))->toBe('INV-0005')
        ->and(($this->issue)()->json('data.number'))->toBe('INV-0004')->and(($this->issue)()->json('data.number'))->toBe('INV-0006')->and(($this->issue)(['number' => '2026/12'])->json('data.number'))->toBe('2026/12');

    ($this->client)()->postJson('/api/v1/invoices', ['contact_id' => $this->contact->id, 'number' => 'INV-0002', 'items' => [['description' => 'x', 'unit_amount' => money(1)]]])->assertValidationFailed(['number'])->assertContract();
    ($this->client)()->patchJson('/api/v1/invoice-settings', ['prefix' => null, 'next_number' => 99, 'digits' => 2])->assertOk()->assertContract()->assertJsonPath('data.next_number_text', '99');
    expect(($this->issue)()->json('data.number'))->toBe('99')->and(($this->issue)()->json('data.number'))->toBe('100');
    // Back to where numbers are taken.
    ($this->client)()->patchJson('/api/v1/invoice-settings', ['next_number' => 99])->assertOk();
    expect(($this->issue)()->json('data.number'))->toBe('101');
});

it('keeps who sent it and who gets it', function () {
    ($this->client)()->patchJson('/api/v1/invoice-settings', ['business_name' => 'Omar Hassan', 'address' => 'Cairo', 'payment_details' => 'Bank 1', 'due_days' => 3])->assertOk();
    $draft = invoiceOf($this->workspace, ['contact_id' => $this->contact->id]);
    $issued = ($this->issue)()->assertOk()->assertContract();
    ($this->client)()->patchJson('/api/v1/invoice-settings', ['business_name' => null, 'payment_details' => 'Bank 2'])->assertOk();
    ($this->client)()->patchJson("/api/v1/contacts/{$this->contact->id}", ['name' => 'Nile Group', 'email' => 'new@nile.example'])->assertOk();

    $again = ($this->client)()->getJson('/api/v1/invoices/'.$issued->json('data.id'))->assertContract();
    expect($again->json('data.from'))->toEqual(['name' => 'Omar Hassan', 'tagline' => null, 'address' => 'Cairo', 'payment_details' => 'Bank 1'])->and($again->json('data.to.email'))->toBe('old@nile.example')
        ->and($again->json('data.to.name'))->toBe('Nile Coffee')->and($again->json('data.contact.name'))->toBe('Nile Group')
        ->and($again->json('data.issued_on'))->toBe('2026-12-21')->and($again->json('data.due_on'))->toBe('2026-12-24')->and($again->json('data.language'))->toBe('ar');
    ($this->client)()->getJson("/api/v1/dues/{$again->json('data.due_id')}")->assertJsonPath('data.title', 'فاتورة INV-0001');
    ($this->client)()->getJson("/api/v1/invoices/{$draft->id}")->assertJsonPath('data.from', ['name' => 'مكتب عمر', 'tagline' => null, 'address' => 'Cairo', 'payment_details' => 'Bank 2'])->assertJsonPath('data.to.name', 'Nile Group');
});

it('tells other modules, with ids only', function () {
    Event::fake([InvoiceSent::class, InvoicePaid::class]);
    $invoice = invoiceOf($this->workspace, ['contact_id' => $this->contact->id], isIssued: true);
    $account = Accounts::make($this->workspace);
    ($this->client)()->postJson("/api/v1/invoices/{$invoice->id}/pay", ['account_id' => $account->id, 'amount' => money(1)])->assertCreated();
    Event::assertNotDispatched(InvoicePaid::class);
    ($this->client)()->postJson("/api/v1/invoices/{$invoice->id}/pay", ['account_id' => $account->id])->assertCreated();
    Event::assertDispatched(fn (InvoiceSent $event) => $event->workspaceId === $this->workspace->id && $event->invoiceId === $invoice->id);
    Event::assertDispatchedTimes(InvoicePaid::class, 1);
});

it('issues once for one key', function () {
    $id = invoiceOf($this->workspace, ['contact_id' => $this->contact->id])->id;
    $first = ($this->client)()->withHeader('Idempotency-Key', 'issue-1')->postJson("/api/v1/invoices/{$id}/issue")->assertOk();
    expect(($this->client)()->withHeader('Idempotency-Key', 'issue-1')->postJson("/api/v1/invoices/{$id}/issue")->assertOk()->json('data.number'))->toBe($first->json('data.number'));
});
