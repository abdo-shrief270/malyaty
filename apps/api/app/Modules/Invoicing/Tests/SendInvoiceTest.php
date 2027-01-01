<?php

use App\Modules\Auth\Models\User;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Invoicing\Jobs\SendInvoiceMail;
use App\Modules\Invoicing\Mail\InvoiceMail;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Email;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    Carbon::setTestNow('2026-12-20 10:00:00');
    $this->workspace = Tenants::workspace(User::factory()->create(['name' => 'Omar <b>Hassan</b>', 'email' => 'omar@example.com']), ['base_currency' => 'EGP']);
    Features::enable($this->workspace, 'projects', 'invoicing');
    $this->contact = contactOf($this->workspace, 'Nile & Sons', ['email' => 'pay@nile.example']);
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
    ($this->client)()->patchJson('/api/v1/invoice-settings', ['business_name' => 'Omar "Web" <Design>'])->assertOk();
    $this->draft = fn (array $data = []): string => invoiceOf($this->workspace, ['contact_id' => $this->contact->id, ...$data], 2000000)->id;
    $this->send = fn (string $id, array $body = [], $user = null) => ($this->client)($user)->postJson("/api/v1/invoices/{$id}/send", $body);
    $this->sent = fn (): array => Mail::mailer()->getSymfonyTransport()->messages()->map(fn (SentMessage $message): Email => $message->getOriginalMessage())->all();
});

it('mails the PDF in the language of the invoice', function (string $language, string $subject, array $says) {
    $id = ($this->draft)(['language' => $language, 'issued_on' => '2026-12-31', 'due_on' => '2027-01-14', 'number' => '../12']);
    ($this->send)($id, ['message' => "Hello <script>alert(1)</script>\nhttps://pay.example/x", 'copy_me' => true])->assertOk()->assertContract()
        ->assertJsonPath('data.status', 'sent')->assertJsonPath('data.last_sent_at', '2026-12-20T10:00:00Z')->assertJsonPath('data.last_sent_to', 'pay@nile.example')->assertJsonPath('data.sent_count', 1);

    [$mail] = ($this->sent)();
    $html = (string) $mail->getHtmlBody();
    expect($mail->getSubject())->toBe($subject)->and($mail->getTo()[0]->getAddress())->toBe('pay@nile.example')->and($mail->getCc())->toBe([])->and($mail->getBcc()[0]->getAddress())->toBe('omar@example.com')
        ->and($mail->getFrom()[0]->getAddress())->toBe(config('mail.from.address'))->and($mail->getFrom()[0]->getName())->toBe('Omar "Web" <Design>')
        ->and($mail->getReplyTo()[0]->getAddress())->toBe('omar@example.com')
        ->and($html)->toContain('Hello &lt;script&gt;alert(1)&lt;/script&gt;<br />')->toContain('Omar &lt;b&gt;Hassan&lt;/b&gt;')->toContain('omar@example.com')->toContain((string) config('app.name'))->toContain(...$says)
        ->not->toContain('<a')->not->toContain('<script')->not->toContain('<b>')->not->toContain('invoicing::');
    [$pdf] = $mail->getAttachments();
    expect($pdf->getFilename())->toBe('12.pdf')->and($pdf->getContentType())->toBe('application/pdf')->and($pdf->getBody())->toStartWith('%PDF-');
    expect(logOf($this->workspace, $id)->pluck('action')->all())->toContain('invoice.emailed')->and(logOf($this->workspace, $id)->toJson())->not->toContain('nile.example')->not->toContain('script');
})->with([
    'en' => ['en', 'Invoice ../12 from Omar "Web" <Design>', ['dir="ltr"', 'EGP 20,000', 'January 14, 2027', 'sent this through']],
    'ar' => ['ar', 'فاتورة ../12 من Omar "Web" <Design>', ['dir="rtl"', '20,000 ج.م', '14 يناير 2027', 'هذه الرسالة من خلال']],
]);

it('sends it again, also elsewhere, and greets by itself', function () {
    $id = ($this->draft)(['language' => 'en']);
    ($this->send)($id)->assertOk();
    ($this->client)()->patchJson("/api/v1/contacts/{$this->contact->id}", ['email' => 'new@nile.example'])->assertOk();
    // To the address the invoice was issued with.
    ($this->send)($id)->assertOk()->assertJsonPath('data.last_sent_to', 'pay@nile.example')->assertJsonPath('data.number', 'INV-0001');
    ($this->send)($id, ['to' => 'boss@nile.example', 'message' => null])->assertOk()->assertJsonPath('data.sent_count', 3)->assertJsonPath('data.last_sent_to', 'boss@nile.example');
    $mails = ($this->sent)();
    expect($mails)->toHaveCount(3)->and($mails[2]->getTo()[0]->getAddress())->toBe('boss@nile.example')->and($mails[2]->getBcc())->toBe([])->and((string) $mails[0]->getHtmlBody())->toContain('Hello Nile &amp; Sons, here is your invoice');
});

it('mails after the commit, encrypted, and not what was cancelled', function () {
    Queue::fake();
    Mail::fake();
    $id = ($this->draft)();
    ($this->send)($id)->assertOk();
    $job = null;
    Queue::assertPushed(function (SendInvoiceMail $pushed) use (&$job) {
        $job = $pushed;

        return $pushed instanceof ShouldBeEncrypted && $pushed->afterCommit === true;
    });
    $run = fn () => Tenants::within($this->workspace, fn () => app()->call([$job, 'handle']));
    $run();
    Mail::assertSent(InvoiceMail::class, 1);
    ($this->client)()->postJson("/api/v1/invoices/{$id}/void")->assertOk();
    $run();
    Mail::assertSent(InvoiceMail::class, 1);
    ($this->send)($id)->assertApiError(409, 'invoice_is_void')->assertContract();
});

it('mails only for a sender who may still send it', function (Closure $change, bool $isSent) {
    Queue::fake();
    Mail::fake();
    $sender = Tenants::member($this->workspace, Role::MEMBER);
    $id = invoiceOf($this->workspace, ['contact_id' => $this->contact->id], 2000000, by: $sender)->id;
    ($this->send)($id, user: $sender)->assertOk();
    $membership = fn (array $data) => Tenants::within($this->workspace, fn () => WorkspaceMember::query()->where('user_id', $sender->id)->sole()->forceFill($data)->save());
    $change($sender, $membership);

    $job = Queue::pushed(SendInvoiceMail::class)->sole();
    Tenants::within($this->workspace, fn () => app()->call([$job, 'handle']));
    Mail::assertSent(InvoiceMail::class, $isSent ? 1 : 0);
})->with([
    'as they were' => [fn () => null, true],
    'an admin now' => [fn ($sender, $membership) => $membership(['role_id' => Role::system(Role::ADMIN)->id]), true],
    'a viewer now' => [fn ($sender, $membership) => $membership(['role_id' => Role::system(Role::VIEWER)->id]), false],
    'suspended in the workspace' => [fn ($sender, $membership) => $membership(['status' => WorkspaceMember::SUSPENDED]), false],
    'not a member any more' => [fn ($sender) => DB::table('workspace_members')->where('user_id', $sender->id)->delete(), false],
    'suspended by support' => [fn ($sender) => $sender->delete(), false],
    'with another address' => [fn ($sender) => $sender->forceFill(['email_verified_at' => null])->save(), false],
]);

it('does not mail it twice to an address when it was sent there again meanwhile', function () {
    Queue::fake();
    Mail::fake();
    $id = ($this->draft)();
    foreach (['pay@nile.example', 'boss@nile.example', 'PAY@nile.example', 'third@nile.example'] as $to) {
        ($this->send)($id, ['to' => $to])->assertOk();
    }
    $jobs = Queue::pushed(SendInvoiceMail::class);
    // The first one failed, and a super-admin tries all of them again.
    foreach ([3, 0, 2, 1] as $which) {
        Tenants::within($this->workspace, fn () => app()->call([unserialize(serialize($jobs[$which])), 'handle']));
    }
    $to = Mail::sent(InvoiceMail::class)->map(fn (InvoiceMail $mail): string => $mail->to[0]['address'])->all();
    expect($to)->toBe(['third@nile.example', 'PAY@nile.example', 'boss@nile.example']);
    expect(logOf($this->workspace, $id)->toJson())->not->toContain('nile.example');
});

it('keeps the address out of the log when the mail fails, and the invoice issued', function () {
    Queue::fake();
    $id = ($this->draft)();
    ($this->send)($id)->assertOk();
    Mail::extend('broken', fn () => new class extends AbstractTransport
    {
        protected function doSend(SentMessage $message): void
        {
            throw new TransportException('550 <pay@nile.example> is unknown', 550);
        }

        public function __toString(): string
        {
            return 'broken';
        }
    });
    config(['mail.default' => 'broken', 'mail.mailers.broken' => ['transport' => 'broken']]);
    $job = Queue::pushed(SendInvoiceMail::class)->sole();
    expect(fn () => Tenants::within($this->workspace, fn () => app()->call([$job, 'handle'])))->toThrow(function (RuntimeException $e) {
        expect($e->getMessage())->toContain('550')->not->toContain('nile.example')->and($e->getPrevious())->toBeNull();
    });
    ($this->client)()->getJson("/api/v1/invoices/{$id}")->assertJsonPath('data.status', 'sent');
});

it('asks for a verified address and for somewhere to send it', function () {
    Mail::fake();
    $id = invoiceOf($this->workspace, ['contact_id' => contactOf($this->workspace, 'No mail')->id])->id;
    ($this->send)($id)->assertValidationFailed(['to'])->assertContract();
    foreach ([['to' => 'x'], ['to' => "a@b.example\nBcc: c@d.example"], ['message' => str_repeat('x', 1001)], ['copy_me' => 'maybe']] as $body) {
        ($this->send)($id, $body)->assertValidationFailed([array_key_first($body)])->assertContract();
    }
    $this->workspace->owner->forceFill(['email_verified_at' => null])->save();
    ($this->send)($id, ['to' => 'a@b.example'])->assertApiError(403, 'email_not_verified')->assertContract();
    ($this->client)()->getJson("/api/v1/invoices/{$id}")->assertJsonPath('data.status', 'draft');
    Mail::assertNothingOutgoing();
});

it('refuses an address that no mail can go to', function () {
    $id = ($this->draft)();
    foreach (['a(b)@x.example', 'a@localhost', '(c)a@x.example', 'a@x.example(c)', 'عمر@x.example', 'a..b@x.example', 'a@-x.example', 'a@x', 'Omar <a@x.example>', '"a b"@x.example'] as $address) {
        ($this->send)($id, ['to' => $address])->assertValidationFailed(['to'])->assertContract()->assertJsonPath('error.details.fields.to.0', __('invoicing::errors.to_invalid'));
        Tenants::within($this->workspace, fn () => $this->contact->update(['email' => $address]));
        ($this->send)($id)->assertValidationFailed(['to'])->assertContract()->assertJsonPath('error.details.fields.to.0', __('invoicing::errors.client_address_invalid'));
    }
    ($this->client)()->getJson("/api/v1/invoices/{$id}")->assertJsonPath('data.status', 'draft');
    expect(($this->sent)())->toBe([]);

    // What passes goes through a mailer.
    config(['mail.default' => 'log']);
    foreach (['first.last+tag@pay.x.example', "o'neil_1@x-y.example", 'a@مثال.مصر'] as $address) {
        ($this->send)($id, ['to' => $address])->assertOk()->assertJsonPath('data.last_sent_to', $address);
    }
});

it('counts no mail that a transaction around it takes back', function () {
    Queue::fake();
    $id = ($this->draft)();
    $counted = fn (): array => array_map(fn (string $key): int => (int) RateLimiter::attempts("invoice-mails:{$key}"), ["user:{$this->workspace->owner->id}", "workspace:{$this->workspace->id}"]);
    ($this->send)($id)->assertOk();
    expect($counted())->toBe([1, 1]);

    DB::beginTransaction();
    ($this->send)($id)->assertOk();
    expect($counted())->toBe([2, 2]);
    DB::rollBack();
    expect($counted())->toBe([1, 1]);

    // One that fails by itself comes back once, not again with what is around it.
    DB::beginTransaction();
    ($this->send)(invoiceOf($this->workspace, ['contact_id' => $this->contact->id], 0)->id)->assertApiError(422, 'invoice_total_zero');
    expect($counted())->toBe([1, 1]);
    DB::rollBack();
    expect($counted())->toBe([1, 1]);
});

it('sends only so many', function () {
    Mail::fake();
    config(['invoicing.mails_per_hour' => 2, 'invoicing.mails_per_day' => 3]);
    $id = ($this->draft)();
    // What is refused does not count.
    ($this->send)(invoiceOf($this->workspace, ['contact_id' => $this->contact->id], 0)->id)->assertApiError(422, 'invoice_total_zero')->assertContract();
    ($this->send)($id)->assertOk();
    ($this->send)($id)->assertOk();
    $refused = ($this->send)($id)->assertApiError(429, 'rate_limited')->assertContract();
    expect($refused->headers->get('Retry-After'))->toBe('3600')->and(RateLimiter::attempts("invoice-mails:workspace:{$this->workspace->id}"))->toBe(2);

    $other = Tenants::member($this->workspace, 'admin');
    ($this->send)($id, user: $other)->assertOk();
    ($this->send)($id, user: $other)->assertApiError(429, 'rate_limited');
    ($this->client)()->getJson("/api/v1/invoices/{$id}")->assertJsonPath('data.sent_count', 3);
    $this->travel(61)->minutes();
    ($this->send)($id)->assertApiError(429, 'rate_limited');
    $this->travel(24)->hours();
    ($this->send)($id)->assertOk();
    Mail::assertSent(InvoiceMail::class, 4);
});
