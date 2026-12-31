<?php

namespace App\Modules\Invoicing\Support;

use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Kernel\Http\Errors\ApiException;

/** The refusals of this module, with its messages. */
final class Refused
{
    /**
     * `422 validation_failed`
     *
     * @param  array<string, string>  $problems  a message of `invoicing::errors` by field
     */
    public static function fields(array $problems): ApiException
    {
        return ApiException::unprocessable('validation_failed', details: ['fields' => array_map(fn (string $message): array => [(string) __('invoicing::errors.'.$message)], $problems)]);
    }

    public static function field(string $field, string $message): ApiException
    {
        return self::fields([$field => $message]);
    }

    public static function conflict(string $code): ApiException
    {
        return ApiException::conflict($code, (string) __('invoicing::errors.'.$code));
    }

    public static function unlessDraft(Invoice $invoice): void
    {
        if (! $invoice->isDraft()) {
            throw self::conflict('invoice_not_draft');
        }
    }

    public static function unlessIssued(Invoice $invoice): void
    {
        if ($invoice->isDraft() || $invoice->status === Invoice::VOID) {
            throw self::conflict($invoice->isDraft() ? 'invoice_is_draft' : 'invoice_is_void');
        }
    }
}
