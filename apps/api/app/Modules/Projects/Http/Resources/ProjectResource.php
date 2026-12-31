<?php

namespace App\Modules\Projects\Http\Resources;

use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Support\ProjectNumbers;
use App\Modules\Projects\Support\ProjectUsage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * A list loads `contact` and the numbers (ProjectNumbers::with()) first. The answers with one project have its milestones: make
 * those with one().
 *
 * @mixin Project
 */
final class ProjectResource extends JsonResource
{
    public static function one(Project $project): self
    {
        app(ProjectNumbers::class)->load($project->newCollection([$project]));

        return new self($project->load(['contact', 'milestones' => MilestoneResource::load(...)]));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'contact' => ['id' => $this->contact->id, 'name' => $this->contact->name],
            'status' => $this->status,
            'billing_type' => $this->billing_type,
            'currency' => $this->currency,
            'contract_amount' => $this->contract,
            'hourly_rate' => $this->hourly_rate,
            'budget' => $this->budget,
            'starts_on' => $this->starts_on,
            'ends_on' => $this->ends_on,
            'notes' => $this->notes,
            ...$this->resource->numbers ?? [],
            ...$this->resource->relationLoaded('milestones') ? [
                'is_billed' => app(ProjectUsage::class)->isBilled($this->resource),
                'milestones' => MilestoneResource::list($this->resource, $this->milestones),
            ] : [],
            'can' => ['update' => Gate::allows('update', $this->resource), 'delete' => Gate::allows('delete', $this->resource)],
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
