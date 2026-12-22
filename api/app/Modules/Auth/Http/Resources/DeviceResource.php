<?php

namespace App\Modules\Auth\Http\Resources;

use App\Modules\Auth\Actions\CompleteSignIn;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Models\UserDevice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin UserDevice
 */
final class DeviceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $user = $request->user();

        return [
            'id' => $this->id,
            'platform' => $this->platform,
            'name' => $this->name,
            'current' => $user instanceof User && CompleteSignIn::currentDevice($request, $user)?->id === $this->id,
            'last_seen_at' => $this->last_seen_at->toIso8601ZuluString(),
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
