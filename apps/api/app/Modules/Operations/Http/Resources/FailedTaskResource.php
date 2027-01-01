<?php

namespace App\Modules\Operations\Http\Resources;

use App\Modules\Operations\Models\FailedTask;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A failed task, as the panel shows it. Never its payload or the words of its exception: they name people.
 *
 * @mixin FailedTask
 */
final class FailedTaskResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'key' => $this->resource->taskKey(),
            'failed_at' => $this->failed_at->toIso8601ZuluString(),
            'attempts' => $this->resource->attempts(),
            'reason' => $this->resource->reason(),
            'exception' => $this->resource->exceptionName(),
            'can_retry' => $this->resource->canRetry(),
        ];
    }
}
