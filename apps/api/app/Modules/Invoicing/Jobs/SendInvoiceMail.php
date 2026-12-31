<?php

namespace App\Modules\Invoicing\Jobs;

use App\Modules\Auth\Models\User;
use App\Modules\Invoicing\Mail\InvoiceMail;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Invoicing\Support\InvoicePdf;
use App\Modules\Kernel\Concerns\WorkspaceAware;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Exception\RfcComplianceException;

/**
 * Makes the PDF and mails it. Encrypted, as it carries an address and what somebody wrote to their client. If it fails for
 * good the invoice stays issued, and can be sent again.
 */
final class SendInvoiceMail implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable, WorkspaceAware;

    public int $tries = 5;

    public function __construct(
        private readonly string $invoiceId,
        private readonly string $senderId,
        private readonly string $to,
        private readonly ?string $message,
        private readonly bool $copyMe,
    ) {
        $this->captureWorkspace();
    }

    /**
     * Seconds to wait before each next try, as the other mails do.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 60, 180, 600];
    }

    public function handle(InvoicePdf $pdf): void
    {
        $invoice = Invoice::query()->with(['items', 'due', 'contact'])->findOrFail($this->invoiceId);
        $sender = User::query()->find($this->senderId);
        if ($sender === null || $invoice->status === Invoice::VOID) {
            return; // Cancelled, or their account is deleted, in the moment since. Nobody would get the answer.
        }

        try {
            Mail::to($this->to)->send(new InvoiceMail($invoice, $sender, $this->message, $this->copyMe, $pdf->render($invoice)));
        } catch (TransportExceptionInterface|RfcComplianceException $e) {
            // Its own words repeat the address, and they end in the log.
            throw new RuntimeException('An invoice could not be mailed ('.$e::class.', code '.$e->getCode().').');
        }
    }
}
