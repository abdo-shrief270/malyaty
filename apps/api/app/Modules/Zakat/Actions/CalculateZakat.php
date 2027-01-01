<?php

namespace App\Modules\Zakat\Actions;

use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Zakat\Models\ZakatCalculation;
use App\Modules\Zakat\Models\ZakatPayment;
use App\Modules\Zakat\Support\Estimator;
use App\Modules\Zakat\Support\Group;
use App\Modules\Zakat\Support\Hawl;
use App\Modules\Zakat\Support\MemberTurn;
use App\Modules\Zakat\Support\Refused;
use Illuminate\Support\Facades\DB;

/** Keeps what the zakat of the acting member is today as that of the year: one for each day it is due. Calculated again, it takes the place of the one before, unless something was paid of that. */
final class CalculateZakat
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly ExchangeRates $rates,
        private readonly Estimator $estimator,
        private readonly MemberTurn $turn,
        private readonly ActivityLogger $activity,
    ) {}

    public function handle(): ZakatCalculation
    {
        return DB::transaction(function (): ZakatCalculation {
            $this->turn->take();
            $profile = $this->estimator->profile();
            $today = $this->rates->today();
            $mine = fn (string $day): ?ZakatCalculation => ZakatCalculation::query()->of($this->context->userId())->where('due_on', $day)->first();
            $dueOn = Hawl::dueOn($profile, $today, $mine) ?? $today;
            $calculation = $mine($dueOn) ?? new ZakatCalculation(['owner_user_id' => $this->context->userId(), 'due_on' => $dueOn]);
            if ($calculation->exists && $calculation->payments->contains(fn (ZakatPayment $payment): bool => $payment->stands())) {
                throw Refused::conflict('zakat_has_payments');
            }

            $estimate = $this->estimator->of($profile);
            $due = $estimate->due();
            if ($due === null || $estimate->nisab === null || $estimate->withoutPrice !== []) {
                throw Refused::conflict('metal_price_missing');
            }
            if ($estimate->missing !== []) {
                throw ApiException::unprocessable('exchange_rate_missing', (string) __('zakat::errors.exchange_rate_missing', ['currencies' => implode(', ', $estimate->missing)]), ['currencies' => $estimate->missing]);
            }
            $lines = fn (array $groups): array => array_map(fn (Group $group): array => ['kind' => $group->kind, 'count' => count($group->items), 'amount' => $group->amount->amount], $groups);
            $calculation->fill([
                'calculated_on' => $today, 'calendar' => $profile->calendar, 'nisab_basis' => $profile->nisab_basis, 'currency' => $due->currency,
                'zakatable_amount' => $estimate->zakatable->amount, 'nisab_amount' => $estimate->nisab->amount, 'due_amount' => $due->amount,
                'breakdown' => ['counted' => $lines($estimate->counted), 'deducted' => $lines($estimate->deducted)],
            ])->save();
            $this->activity->record('zakat.calculated', $calculation, $calculation->only(['due_on', 'currency', 'zakatable_amount', 'due_amount']));

            return $calculation;
        });
    }
}
