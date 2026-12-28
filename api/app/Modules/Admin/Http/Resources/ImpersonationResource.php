<?php

namespace App\Modules\Admin\Http\Resources;

use App\Modules\Admin\Models\Impersonation;
use App\Modules\Auth\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Who acts as whom, and until when. The same shape for the start and for GET /impersonation; the start adds where
 * the web app goes next.
 *
 * @mixin Impersonation
 */
final class ImpersonationResource extends JsonResource
{
    private ?string $redirectTo = null;

    public function redirectingTo(string $path): self
    {
        $this->redirectTo = $path;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var User $user */
        $user = $this->user;
        /** @var User $admin */
        $admin = $this->admin;

        return [
            'user' => UserRef::of($user),
            // The user's side of the app shows who is acting, not how to reach them.
            'admin' => ['id' => $admin->id, 'name' => $admin->name],
            'started_at' => $this->started_at->toIso8601ZuluString(),
            'expires_at' => $this->expires_at->toIso8601ZuluString(),
            ...($this->redirectTo === null ? [] : ['redirect_to' => $this->redirectTo]),
        ];
    }
}
