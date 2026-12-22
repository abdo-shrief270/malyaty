<?php

namespace App\Modules\Currency\Http\Controllers;

use App\Modules\Currency\Actions\RemoveRateOverride;
use App\Modules\Currency\Actions\SetRateOverride;
use App\Modules\Currency\Http\Requests\ListExchangeRatesRequest;
use App\Modules\Currency\Http\Requests\RemoveRateOverrideRequest;
use App\Modules\Currency\Http\Requests\SetRateOverrideRequest;
use App\Modules\Currency\Http\Resources\RateResource;
use App\Modules\Currency\Support\Currencies;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

final class ExchangeRateController
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly Currencies $currencies,
        private readonly ExchangeRates $rates,
    ) {}

    /** What one unit of every foreign currency costs in the workspace's base currency on a day. */
    public function index(ListExchangeRatesRequest $request): AnonymousResourceCollection
    {
        $this->context->authorize('multi_currency.view');

        $base = $this->context->requireWorkspace()->baseCurrency();
        $on = $request->on();
        // A workspace can be in a currency that is not in the list any more. It has no rates then.
        $foreign = $this->currencies->exists($base) ? array_values(array_diff(array_keys($this->currencies->all()), [$base])) : [];
        $rates = $foreign === [] ? [] : array_values($this->rates->against($base, $foreign, $on));

        return RateResource::collection($rates)->additional(['meta' => ['on' => $on, 'base_currency' => $base]]);
    }

    public function override(SetRateOverrideRequest $request, SetRateOverride $set): RateResource
    {
        $this->context->authorize('multi_currency.manage');

        $set->handle($request->on(), $request->base(), $request->quote(), $request->rate());

        return new RateResource($this->rates->rate($request->base(), $request->quote(), $request->on()));
    }

    public function removeOverride(RemoveRateOverrideRequest $request, RemoveRateOverride $remove): Response
    {
        $this->context->authorize('multi_currency.manage');

        $remove->handle($request->on(), $request->base(), $request->quote());

        return response()->noContent();
    }
}
