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
use Closure;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use Symfony\Component\Mime\Address;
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
        $isClients = $to === null;
        $to ??= Parties::client($invoice)['email'] ?? throw Refused::field('to', 'to_needed');
        if (! self::isDeliverable($to)) {
            throw Refused::field('to', $isClients ? 'client_address_invalid' : 'to_invalid');
        }
        $giveBack = $this->countMail($invoice->workspace_id, $sender);

        try {
            return DB::transaction(function () use ($invoice, $sender, $to, $message, $copyMe, $giveBack): Invoice {
                // Also when a transaction of the caller is taken back later on, as the chat does to see what a send would do.
                DB::afterRollBack($giveBack);
                $invoice = $invoice->isDraft() ? $this->issue->handle($invoice) : Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
                $this->refuseCancelled($invoice);
                $count = $invoice->sent_count + 1;
                $invoice->fill(['last_sent_at' => now(), 'last_sent_to' => $to, 'sent_count' => $count, 'mailed_to' => [...$invoice->mailed_to ?? [], mb_strtolower($to) => $count]]);
                PrivateQuery::run(fn () => $invoice->save());
                // Not to which address: the log is read by more people, and longer, than the invoice.
                $this->activity->record('invoice.emailed', $invoice, ['sent_count' => $count]);
                SendInvoiceMail::dispatch($invoice->id, $sender->id, $to, $message, $copyMe, $count)->afterCommit();

                return $invoice;
            });
        } catch (Throwable $e) {
            $giveBack();
            throw $e;
        }
    }

    /** Whether the mailer takes it. The rules for addresses allow more, and the job would only find out after the answer. */
    private static function isDeliverable(string $address): bool
    {
        try {
            // With the domain as it goes over the wire: مثال.مصر is a good one.
            $address = (new Address($address))->getEncodedAddress();
        } catch (InvalidArgumentException) {
            return false;
        }

        // Nothing but ASCII before the @, and a dot after it.
        return filter_var($address, FILTER_VALIDATE_EMAIL) !== false;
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
     * @return Closure(): void takes it back, once however often it is called
     */
    private function countMail(string $workspaceId, User $sender): Closure
    {
        $limits = [
            "invoice-mails:user:{$sender->id}" => [(int) config('invoicing.mails_per_hour'), 3600],
            "invoice-mails:workspace:{$workspaceId}" => [(int) config('invoicing.mails_per_day'), 86400],
        ];
        $isGivenBack = false;
        $giveBack = function () use ($limits, &$isGivenBack): void {
            if ($isGivenBack) {
                return;
            }
            $isGivenBack = true;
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
