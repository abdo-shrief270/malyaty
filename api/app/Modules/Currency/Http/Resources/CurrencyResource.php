<?php

namespace App\Modules\Currency\Http\Resources;

use App\Modules\Currency\Models\Currency;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Currency
 */
final class CurrencyResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'code' => $this->code,
            'name' => $this->displayName(),
            'symbol' => $this->displaySymbol(),
            'minor_unit' => $this->minor_unit,
        ];
    }
}
