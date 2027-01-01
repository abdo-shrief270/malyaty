<?php

use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Transactions\Actions\VoidTransaction;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Zakat\Actions\CalculateZakat;
use App\Modules\Zakat\Actions\PayZakat;
use App\Modules\Zakat\Actions\SaveZakatProfile;
use App\Modules\Zakat\Models\ZakatCalculation;

/**
 * Work for ConcurrencyTest: [what, ...arguments], and that of Holdings.
 *
 * @param  list<mixed>  $work
 */
function performZakat(array $work): string
{
    try {
        match ($work[0]) {
            'calculate' => app(CalculateZakat::class)->handle(),
            'profile' => app(SaveZakatProfile::class)->handle(['calendar' => $work[1]]),
            'pay' => app(PayZakat::class)->handle(ZakatCalculation::query()->firstOrFail(), ['account_id' => $work[1], ...isset($work[2]) ? ['amount' => Money::of($work[2], 'EGP')] : []]),
            'cancel' => ($paid = Transaction::query()->where('status', Transaction::POSTED)->orderBy('id')->first()) && app(VoidTransaction::class)->handle($paid, 'Mistake'),
            default => $answer = performHoldings($work),
        };
    } catch (ApiException $e) {
        return $e->errorCode;
    }

    return $answer ?? 'ok';
}
