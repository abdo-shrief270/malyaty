<?php

namespace App\Modules\Notifications\Http\Resources;

use App\Modules\Auth\Actions\CompleteSignIn;
use App\Modules\Auth\Models\User;
use App\Modules\Notifications\Models\PushDevice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Never with the address.
 *
 * @mixin PushDevice
 */
final class PushDeviceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $user = $request->user();

        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'name' => $this->userDevice->name,
            'is_current' => $user instanceof User && CompleteSignIn::currentDevice($request, $user)?->id === $this->user_device_id,
            'is_lasting' => $this->isLasting(),
            'created_at' => $this->created_at->toIso8601ZuluString(),
            'last_used_at' => $this->last_used_at?->toIso8601ZuluString(),
        ];
    }
}
