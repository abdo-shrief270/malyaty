<?php

namespace App\Modules\Entitlements\Http\Resources;

use App\Modules\Entitlements\Models\UserUiPrefs;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin UserUiPrefs
 */
final class UiPrefsResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $layout = $this->dashboard_layout;

        return [
            'hidden_modules' => $this->hidden_modules,
            'dashboard_layout' => [
                'order' => $layout['order'] ?? [],
                'hidden' => $layout['hidden'] ?? [],
            ],
            'nav_order' => $this->nav_order,
            'quick_actions' => $this->quick_actions,
        ];
    }
}
