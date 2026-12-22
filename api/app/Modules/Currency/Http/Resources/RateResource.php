<?php

namespace App\Modules\Currency\Http\Resources;

use App\Modules\Currency\Support\Rate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Rate
 */
final class RateResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'base' => $this->base,
            'quote' => $this->quote,
            'rate' => $this->rate,
            'rate_on' => $this->rateOn,
            'source' => $this->source,
            'provider' => $this->provider,
            'derived' => $this->derived,
        ];
    }
}
