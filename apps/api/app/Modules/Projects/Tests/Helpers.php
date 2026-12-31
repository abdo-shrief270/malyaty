<?php

use App\Modules\Auth\Models\User;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Kernel\Money\Money;
use App\Modules\Projects\Actions\MarkMilestoneDue;
use App\Modules\Projects\Actions\SaveMilestone;
use App\Modules\Projects\Actions\SaveProject;
use App\Modules\Projects\Models\Milestone;
use App\Modules\Projects\Models\Project;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;

require_once __DIR__.'/../../Transactions/Tests/Helpers.php';

/** A project for a fixed price in the base currency, made by the owner or the user. */
function projectOf(Workspace $workspace, ?Contact $contact = null, array $data = [], ?User $by = null): Project
{
    $contact ??= contactOf($workspace, 'Client');

    return Tenants::within($workspace, fn () => app(SaveProject::class)->handle(null, ['contact_id' => $contact->id, 'name' => 'Website', 'billing_type' => 'fixed', ...$data])->refresh(), as: $by ?? $workspace->owner);
}

function milestoneOf(Workspace $workspace, Project $project, int $amount = 10000, array $data = [], bool $isDue = false): Milestone
{
    return Tenants::within($workspace, function () use ($project, $amount, $data, $isDue): Milestone {
        $milestone = app(SaveMilestone::class)->handle($project, null, ['title' => 'Design', 'amount' => Money::of($amount, $project->currency), ...$data]);

        return ($isDue ? app(MarkMilestoneDue::class)->handle($project, $milestone) : $milestone)->refresh();
    }, as: $workspace->owner);
}

/** The status of a milestone as it is stored, and that of its due. */
function milestoneState(Workspace $workspace, Milestone|string $milestone): array
{
    return Tenants::within($workspace, function () use ($milestone): array {
        $milestone = Milestone::query()->with('due')->findOrFail($milestone instanceof Milestone ? $milestone->id : $milestone);

        return [$milestone->status, $milestone->due?->status];
    });
}
