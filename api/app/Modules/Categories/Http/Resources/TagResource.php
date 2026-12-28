<?php

namespace App\Modules\Categories\Http\Resources;

use App\Modules\Categories\Models\Tag;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * @mixin Tag
 */
final class TagResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'can' => [
                'update' => Gate::allows('update', $this->resource),
                'delete' => Gate::allows('delete', $this->resource),
            ],
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }

    /**
     * The short form inside a row that carries the tag, for the resources of other modules.
     *
     * @return array{id: string, name: string}
     */
    public static function summary(Tag $tag): array
    {
        return ['id' => $tag->id, 'name' => $tag->name];
    }
}
