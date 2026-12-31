<?php

namespace App\Modules\Projects\Http\Resources;

use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Money\Money;
use App\Modules\Projects\Models\Milestone;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Support\BillableWork;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/** `Milestone` in the contract. */
final class MilestoneResource
{
    /**
     * What list() needs with each milestone.
     *
     * @param  Builder<Milestone>|Relation<Milestone, Project, mixed>  $milestones
     */
    public static function load(Builder|Relation $milestones): void
    {
        $milestones->with(['due' => fn ($due) => $due->withWaiting()]);
    }

    public static function one(Project $project, Milestone $milestone): JsonResponse
    {
        $milestone = tap($project->milestones(), self::load(...))->findOrFail($milestone->id);

        return new JsonResponse(['data' => self::list($project, new Collection([$milestone]))[0]]);
    }

    /**
     * @param  Collection<int, Milestone>  $milestones  of this project
     * @return list<array<string, mixed>>
     */
    public static function list(Project $project, Collection $milestones): array
    {
        $today = app(ExchangeRates::class)->today();
        $invoices = app(BillableWork::class)->invoicesOfMilestones(array_map(strval(...), array_values($milestones->modelKeys())));
        $mayUpdate = Gate::allows('update', $project);

        return array_values($milestones->map(function (Milestone $milestone) use ($today, $invoices, $mayUpdate): array {
            $due = $milestone->ownDue();
            $isPlanned = $milestone->status === Milestone::PLANNED;

            return [
                'id' => $milestone->id,
                'title' => $milestone->title,
                'amount' => $milestone->amount,
                'due_on' => $milestone->due_on,
                'status' => $milestone->status,
                'is_overdue' => $due?->isOverdue($today) ?? false,
                'paid' => $due->settled ?? Money::zero($milestone->currency),
                'due_id' => $due?->id,
                'invoice' => $invoices[$milestone->id] ?? null,
                'can' => [
                    'update' => $mayUpdate && ($isPlanned || $milestone->status === Milestone::DUE),
                    // Also when the caller may not see the invoice it is on.
                    'delete' => $mayUpdate && $isPlanned && ! array_key_exists($milestone->id, $invoices),
                    'mark_due' => $mayUpdate && $isPlanned,
                    'undo' => $mayUpdate && $due !== null && ! $due->hasStandingPayments(),
                ],
                'created_at' => $milestone->created_at->toIso8601ZuluString(),
            ];
        })->all());
    }
}
