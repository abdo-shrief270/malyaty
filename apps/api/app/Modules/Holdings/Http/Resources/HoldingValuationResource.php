<?php

namespace App\Modules\Holdings\Http\Resources;

use App\Modules\Holdings\Models\HoldingValuation;
use App\Modules\Kernel\Money\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * `HoldingValuation` in the contract. The currency is that of the holding, which every row of a list shares.
 *
 * @mixin HoldingValuation
 */
final class HoldingValuationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'valued_on' => $this->valued_on,
            'amount' => Money::of($this->amount, (string) $this->holding_currency),
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
