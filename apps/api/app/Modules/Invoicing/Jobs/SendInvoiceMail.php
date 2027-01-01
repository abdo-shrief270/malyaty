<?php

namespace App\Modules\Invoicing\Jobs;

use App\Modules\Auth\Models\User;
use App\Modules\Invoicing\Mail\InvoiceMail;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Invoicing\Support\InvoicePdf;
use App\Modules\Kernel\Concerns\WorkspaceAware;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Support\PermissionResolver;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Gate;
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

    /** Which mail of the invoice this is. Null in a job that was queued before this was counted. */
    private ?int $number = null;

    public function __construct(
        private readonly string $invoiceId,
        private readonly string $senderId,
        private readonly string $to,
        private readonly ?string $message,
        private readonly bool $copyMe,
        int $number,
    ) {
        $this->number = $number;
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

    public function handle(InvoicePdf $pdf, WorkspaceContext $context, PermissionResolver $permissions): void
    {
        $invoice = Invoice::query()->with(['items', 'due', 'contact'])->findOrFail($this->invoiceId);
        $sender = User::query()->find($this->senderId);
        // All of this can have changed since it was queued: a super-admin can try a mail that failed again days later.
        if ($sender === null || $invoice->status === Invoice::VOID || $this->isReplaced($invoice) || ! $this->maySend($sender, $invoice, $context, $permissions)) {
            return;
        }

        try {
            Mail::to($this->to)->send(new InvoiceMail($invoice, $sender, $this->message, $this->copyMe, $pdf->render($invoice)));
        } catch (TransportExceptionInterface|RfcComplianceException $e) {
            // Its own words repeat the address, and they end in the log.
            throw new RuntimeException('An invoice could not be mailed ('.$e::class.', code '.$e->getCode().').');
        }
    }

    /** It was sent to this address again, so the client has it or gets it with that mail. */
    private function isReplaced(Invoice $invoice): bool
    {
        return $this->number !== null && ($invoice->mailed_to[mb_strtolower($this->to)] ?? 0) > $this->number;
    }

    /** As the route and SendInvoice ask it, with what the sender's role holds now. */
    private function maySend(User $sender, Invoice $invoice, WorkspaceContext $context, PermissionResolver $permissions): bool
    {
        $member = WorkspaceMember::query()->where('user_id', $sender->id)->where('status', WorkspaceMember::ACTIVE)->with('role.permissions')->first();

        return $member !== null && $sender->hasVerifiedEmail() && $context->runAs($context->requireWorkspace(), function () use ($sender, $invoice, $context, $permissions, $member): bool {
            $context->actingAs($sender->id, $member->role->key, $permissions->for($member->role));

            return Gate::forUser($sender)->allows('update', $invoice);
        });
    }
}
