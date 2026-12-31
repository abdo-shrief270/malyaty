<?php

namespace App\Modules\Currency\Http\Controllers;

use App\Modules\Currency\Http\Resources\CurrencyResource;
use App\Modules\Currency\Support\Currencies;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final class CurrencyController
{
    /** Every currency, in the order of the codes. A list that hardly changes, the same for everybody: not paged. */
    public function index(Currencies $currencies): AnonymousResourceCollection
    {
        return CurrencyResource::collection(array_values($currencies->all()));
    }
}
