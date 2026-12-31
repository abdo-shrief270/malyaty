<?php

namespace App\Modules\Invoicing\Mail;

use App\Modules\Auth\Models\User;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Invoicing\Support\Display;
use App\Modules\Invoicing\Support\InvoicePdf;
use App\Modules\Invoicing\Support\Parties;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** An invoice to a client, in the language of the invoice. All that somebody typed is text in it, never a link. */
final class InvoiceMail extends Mailable
{
    public function __construct(
        private readonly Invoice $invoice,
        private readonly User $sender,
        private readonly ?string $message,
        private readonly bool $copyMe,
        private readonly string $pdf,
    ) {
        $this->locale($invoice->language);
    }

    public function envelope(): Envelope
    {
        $business = Parties::sender($this->invoice)['name'];

        return new Envelope(
            from: new Address((string) config('mail.from.address'), $business),
            bcc: $this->copyMe ? [new Address($this->sender->email)] : [],
            replyTo: [new Address($this->sender->email, $this->sender->name)],
            subject: $this->say('subject', ['number' => $this->invoice->number, 'business' => $business]),
        );
    }

    public function content(): Content
    {
        $invoice = $this->invoice;
        $business = Parties::sender($invoice)['name'];
        $unpaid = $invoice->due?->remaining() ?? $invoice->total;

        return new Content(view: 'invoicing::mail.invoice', with: [
            'language' => $invoice->language,
            'direction' => $invoice->language === 'ar' ? 'rtl' : 'ltr',
            'business' => $business,
            'heading' => $this->say('subject', ['number' => $invoice->number, 'business' => $business]),
            // The name `message` is taken in every mail view.
            'body' => $this->message ?? $this->say('intro', ['client' => Parties::client($invoice)['name'], 'business' => $business]),
            'rows' => [
                [$this->say('number'), (string) $invoice->number],
                [$this->say('to_pay'), Display::money($unpaid, $invoice->language)],
                [$this->say('pay_by'), Display::day((string) $invoice->due_on, $invoice->language)],
            ],
            'attached' => $this->say('attached', ['sender' => $this->sender->name]),
            'through' => $this->say('through', ['sender' => $this->sender->name, 'email' => $this->sender->email, 'app' => config('app.name')]),
        ]);
    }

    /**
     * @return list<Attachment>
     */
    public function attachments(): array
    {
        return [Attachment::fromData(fn (): string => $this->pdf, InvoicePdf::fileName($this->invoice))->withMime('application/pdf')];
    }

    /**
     * @param  array<string, mixed>  $replace
     */
    private function say(string $key, array $replace = []): string
    {
        return (string) __("invoicing::invoice.mail.{$key}", $replace, $this->invoice->language);
    }
}
