<?php

namespace App\Modules\Zakat\Http\Controllers;

use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Http\Pagination\CursorPage;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Zakat\Actions\CalculateZakat;
use App\Modules\Zakat\Actions\PayZakat;
use App\Modules\Zakat\Actions\SaveZakatProfile;
use App\Modules\Zakat\Http\Requests\PayZakatRequest;
use App\Modules\Zakat\Http\Requests\SaveZakatProfileRequest;
use App\Modules\Zakat\Http\Resources\ZakatCalculationResource;
use App\Modules\Zakat\Models\ZakatCalculation;
use App\Modules\Zakat\Models\ZakatProfile;
use App\Modules\Zakat\Support\Estimate;
use App\Modules\Zakat\Support\Estimator;
use App\Modules\Zakat\Support\Group;
use App\Modules\Zakat\Support\Hawl;
use App\Modules\Zakat\Support\HijriDate;
use App\Modules\Zakat\Support\Item;
use App\Modules\Zakat\Support\Wealth;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** All of it is the acting member's own, whatever their role. */
final class ZakatController
{
    public function __construct(private readonly WorkspaceContext $context, private readonly Estimator $estimator) {}

    public function show(Request $request, ExchangeRates $rates): JsonResponse
    {
        $this->context->authorize('zakat.view');
        $profile = $this->estimator->profile();
        $estimate = $this->estimator->of($profile);
        $today = $rates->today();
        $kept = fn (string $day): ?ZakatCalculation => $this->mine()->where('due_on', $day)->first();
        $dueOn = Hawl::dueOn($profile, $today, $kept);
        $calculation = $dueOn === null ? $this->mine()->orderByDesc('due_on')->first() : $kept($dueOn);
        [, $karat, $grams] = Estimator::NISAB[$profile->nisab_basis];

        return new JsonResponse(['data' => [
            'is_estimate' => true,
            'has_profile' => $profile->exists,
            'calculated_on' => $today,
            'counted' => array_map(self::group(...), $estimate->counted),
            'deducted' => array_map(self::group(...), $estimate->deducted),
            'zakatable' => $estimate->zakatable,
            'nisab' => $estimate->price === null || $estimate->nisab === null ? null : [
                'basis' => $profile->nisab_basis, 'grams' => $grams, 'karat' => $karat, 'price_per_gram' => $estimate->price->price, 'price_on' => $estimate->price->on, 'amount' => $estimate->nisab,
            ],
            'is_due' => $estimate->isDue(),
            'rate_percent' => Estimate::PERCENT[$profile->calendar],
            'due' => $estimate->due(),
            'calendar' => $profile->calendar,
            'due_on' => $dueOn,
            'due_on_hijri' => $dueOn === null ? null : HijriDate::of($dueOn),
            'calculation' => $calculation === null ? null : (new ZakatCalculationResource($calculation))->resolve($request),
            'missing_currencies' => $estimate->missing,
            'without_price' => array_map(fn (Item $item): array => ['id' => $item->id, 'name' => $item->name], $estimate->withoutPrice),
        ]]);
    }

    public function profile(Wealth $wealth): JsonResponse
    {
        $this->context->authorize('zakat.view');

        return self::profileOf($this->estimator->profile(), $wealth);
    }

    public function saveProfile(SaveZakatProfileRequest $request, SaveZakatProfile $save, Wealth $wealth): JsonResponse
    {
        $this->context->authorize('zakat.create');

        return self::profileOf($save->handle($request->fields()), $wealth);
    }

    public function calculate(CalculateZakat $calculate): JsonResponse
    {
        $this->context->authorize('zakat.create');

        return $this->one($calculate->handle()->id);
    }

    public function calculations(Request $request): JsonResponse
    {
        $this->context->authorize('zakat.view');

        return CursorPage::respond($this->mine()->orderByDesc('due_on'), $request, ZakatCalculationResource::class);
    }

    public function pay(PayZakatRequest $request, string $id, PayZakat $pay): JsonResponse
    {
        $this->context->authorize('zakat.create');
        $calculation = $this->mine()->findOrFail($id);
        Gate::authorize('create', Transaction::class);

        return $this->one($pay->handle($calculation, $request->payment())->id);
    }

    private function one(string $id): JsonResponse
    {
        return (new ZakatCalculationResource($this->mine()->findOrFail($id)))->response()->setStatusCode(201);
    }

    /**
     * @return Builder<ZakatCalculation>
     */
    private function mine(): Builder
    {
        return ZakatCalculationResource::load(ZakatCalculation::query()->of($this->context->userId()));
    }

    private static function profileOf(ZakatProfile $profile, Wealth $wealth): JsonResponse
    {
        return new JsonResponse(['data' => [
            'is_saved' => $profile->exists,
            'nisab_basis' => $profile->nisab_basis,
            'calendar' => $profile->calendar,
            'hawl_starts_on' => $profile->hawl_starts_on,
            'hawl_starts_on_hijri' => $profile->hawl_starts_on === null ? null : HijriDate::of($profile->hawl_starts_on),
            'choices' => array_map(fn (Item $item): array => [
                'type' => $item->type, 'id' => $item->id, 'name' => $item->name, 'kind' => $item->kind, 'amount' => $item->amount,
                'is_deducted' => $item->isDeducted, 'counts' => $item->counts, 'by_default' => $item->byDefault,
            ], $wealth->of($profile)),
        ]]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function group(Group $group): array
    {
        return ['kind' => $group->kind, 'count' => count($group->items), 'amount' => $group->amount, 'items' => array_map(fn (Item $item): array => [
            'type' => $item->type, 'id' => $item->id, 'name' => $item->name, 'person' => $item->person, 'due_on' => $item->dueOn, 'grams' => $item->grams, 'karat' => $item->karat, 'amount' => $item->amount,
        ], $group->items)];
    }
}
