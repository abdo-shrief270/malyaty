<?php

namespace App\Modules\Invoicing\Actions;

use App\Modules\Auth\Models\User;
use App\Modules\Contacts\Support\PrivateQuery;
use App\Modules\Invoicing\Jobs\SendInvoiceMail;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Invoicing\Support\Parties;
use App\Modules\Invoicing\Support\Refused;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Http\Errors\ApiException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/** Emails an invoice, and issues it first if it is a draft. The mail goes out after the commit (SendInvoiceMail). */
final class SendInvoice
{
    public function __construct(private readonly IssueInvoice $issue, private readonly ActivityLogger $activity) {}

    /**
     * @param  User  $sender  whom the client answers, so their address must be one they have shown to be theirs
     * @param  string|null  $to  null for the address of the client
     *
     * @throws ApiException `403 email_not_verified`, `409 invoice_is_void`, `422 validation_failed` on `to`, and what IssueInvoice refuses
     * @throws ThrottleRequestsException
     */
    public function handle(Invoice $invoice, User $sender, ?string $to = null, ?string $message = null, bool $copyMe = false): Invoice
    {
        if (! $sender->hasVerifiedEmail()) {
            throw ApiException::forbidden('email_not_verified', (string) __('invoicing::errors.email_not_verified'));
        }
        $this->refuseCancelled($invoice);
        $to ??= Parties::client($invoice)['email'] ?? throw Refused::field('to', 'to_needed');
        $giveBack = $this->countMail($invoice->workspace_id, $sender);

        try {
            return DB::transaction(function () use ($invoice, $sender, $to, $message, $copyMe): Invoice {
                $invoice = $invoice->isDraft() ? $this->issue->handle($invoice) : Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
                $this->refuseCancelled($invoice);
                $invoice->fill(['last_sent_at' => now(), 'last_sent_to' => $to, 'sent_count' => $invoice->sent_count + 1]);
                PrivateQuery::run(fn () => $invoice->save());
                // Not to which address: the log is read by more people, and longer, than the invoice.
                $this->activity->record('invoice.emailed', $invoice, ['sent_count' => $invoice->sent_count]);
                SendInvoiceMail::dispatch($invoice->id, $sender->id, $to, $message, $copyMe)->afterCommit();

                return $invoice;
            });
        } catch (Throwable $e) {
            $giveBack();
            throw $e;
        }
    }

    private function refuseCancelled(Invoice $invoice): void
    {
        if ($invoice->status === Invoice::VOID) {
            throw Refused::conflict('invoice_is_void');
        }
    }

    /**
     * Counts a mail towards both limits, before anything is locked. Counting first and looking after keeps two requests at
     * once from both being the last one.
     *
     * @return callable(): void takes it back
     */
    private function countMail(string $workspaceId, User $sender): callable
    {
        $limits = [
            "invoice-mails:user:{$sender->id}" => [(int) config('invoicing.mails_per_hour'), 3600],
            "invoice-mails:workspace:{$workspaceId}" => [(int) config('invoicing.mails_per_day'), 86400],
        ];
        $giveBack = function () use ($limits): void {
            foreach ($limits as $key => [, $seconds]) {
                RateLimiter::decrement($key, $seconds);
            }
        };
        $reached = null;
        foreach ($limits as $key => [$most, $seconds]) {
            $reached = RateLimiter::hit($key, $seconds) > $most ? $key : $reached;
        }
        if ($reached !== null) {
            $giveBack();
            throw new ThrottleRequestsException(headers: ['Retry-After' => max(1, RateLimiter::availableIn($reached))]);
        }

        return $giveBack;
    }
}
