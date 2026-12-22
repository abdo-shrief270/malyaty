<?php

namespace App\Modules\Auth\Http\Resources;

use App\Modules\Auth\Support\AuthResult;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property AuthResult $resource
 */
final class AuthResultResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'two_factor_required' => $this->resource->twoFactorRequired,
            'challenge' => $this->resource->challenge,
            'user' => $this->resource->user === null ? null : (new UserResource($this->resource->user))->resolve($request),
            'token' => $this->resource->token,
            'device' => $this->resource->device === null ? null : (new DeviceResource($this->resource->device))->resolve($request),
        ];
    }
}
