<?php

namespace App\Modules\Transactions\Support;

use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Transactions\Models\Transaction;

/** The refusals of this module, each made in one place. */
final class Refused
{
    /**
     * `422 validation_failed` on a field, with a message of this module.
     *
     * @param  array<string, int|string>  $replace
     */
    public static function field(string $field, string $message, array $replace = []): ApiException
    {
        return self::fields([$field => $message], $replace);
    }

    /**
     * @param  array<string, string>  $messages  by field
     * @param  array<string, int|string>  $replace
     */
    public static function fields(array $messages, array $replace = []): ApiException
    {
        return ApiException::unprocessable('validation_failed', details: ['fields' => array_map(fn (string $message) => [__('transactions::errors.'.$message, $replace)], $messages)]);
    }

    /** It is not in a status this can start from. */
    public static function status(Transaction $transaction): ApiException
    {
        if ($transaction->status === Transaction::VOID) {
            return ApiException::conflict('transaction_is_void', __('transactions::errors.transaction_is_void'));
        }

        return ApiException::conflict('transaction_wrong_status', __('transactions::errors.wrong_status_'.$transaction->status), ['status' => $transaction->status]);
    }

    public static function notADraft(Transaction $transaction): ApiException
    {
        $isVoid = $transaction->status === Transaction::VOID;

        return ApiException::conflict(
            'transaction_not_a_draft',
            __('transactions::errors.'.($isVoid ? 'transaction_is_void' : 'transaction_not_a_draft')),
            ['status' => $transaction->status, 'use' => $isVoid ? null : 'void'],
        );
    }

    /** A change of what a posted one counts for, held back by a PostingRule. */
    public static function needsApproval(): ApiException
    {
        return ApiException::conflict('transaction_needs_approval', __('transactions::errors.transaction_needs_approval'));
    }

    public static function inUse(string $module, string $reason): ApiException
    {
        return ApiException::conflict('transaction_in_use', $reason, ['module' => $module]);
    }

    /** One side of a transfer is on an account the member does not see. */
    public static function sideHidden(): ApiException
    {
        return ApiException::forbidden('forbidden', __('transactions::errors.transfer_side_hidden'));
    }

    public static function ofSomebodyElse(): ApiException
    {
        return ApiException::forbidden('forbidden', __('transactions::errors.hides_from_others'));
    }
}
