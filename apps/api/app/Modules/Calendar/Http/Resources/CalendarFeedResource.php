<?php

namespace App\Modules\Calendar\Http\Resources;

use App\Modules\Calendar\Models\CalendarFeed;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * `CalendarFeed` in the contract.
 *
 * @mixin CalendarFeed
 */
final class CalendarFeedResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'include' => $this->include,
            'shows_amounts' => $this->shows_amounts,
            'can' => ['update' => Gate::allows('update', $this->resource), 'delete' => Gate::allows('delete', $this->resource)],
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
