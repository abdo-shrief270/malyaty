<?php

namespace App\Modules\Assistant\Http\Resources;

use App\Modules\Ai\Support\AiFailed;
use App\Modules\Assistant\Models\Insight;

/** `AssistantInsight` in the contract, also for a month nothing was asked about. */
final class InsightResource
{
    /**
     * @return array<string, mixed>
     */
    public static function of(string $month, ?Insight $insight): array
    {
        $isLost = $insight?->isLost() === true;

        return [
            'month' => $month,
            'status' => $isLost ? Insight::FAILED : $insight->status ?? 'none',
            'error' => $isLost ? AiFailed::UNAVAILABLE : $insight?->error,
            'headline' => $insight?->headline,
            'points' => $insight->points ?? [],
            'written_at' => $insight?->written_at?->toIso8601ZuluString(),
        ];
    }
}
