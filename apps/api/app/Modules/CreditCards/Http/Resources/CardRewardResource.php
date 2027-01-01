<?php

namespace App\Modules\CreditCards\Http\Resources;

use App\Modules\CreditCards\Models\CardReward;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * `CardReward` in the contract.
 *
 * @mixin CardReward
 */
final class CardRewardResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return $this->resource->only(['id', 'kind', 'value', 'earned_on', 'note']);
    }
}
