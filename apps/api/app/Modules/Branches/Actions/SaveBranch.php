<?php

namespace App\Modules\Branches\Actions;

use App\Modules\Branches\Models\Branch;
use App\Modules\Branches\Support\Refused;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** Adds a branch or changes one, archives it and brings it back. What was recorded for it stays as it is. */
final class SaveBranch
{
    public function __construct(private readonly WorkspaceContext $context, private readonly ActivityLogger $activity) {}

    /**
     * @param  Branch|null  $branch  null for a new one, which needs a `name`
     * @param  array{name?: string, code?: string|null, is_archived?: bool}  $data  only what changes
     */
    public function handle(?Branch $branch, array $data): Branch
    {
        // Two at once can pass it by one, which hurts nobody.
        if ($branch === null && Branch::query()->count() >= Branch::MAX_PER_WORKSPACE) {
            throw Refused::conflict('branch_limit_reached', ['limit' => Branch::MAX_PER_WORKSPACE]);
        }

        try {
            return DB::transaction(function () use ($branch, $data): Branch {
                $branch = $branch === null ? new Branch(['created_by' => $this->context->userId()]) : Branch::query()->lock('for no key update')->findOrFail($branch->id);
                $branch->fill($data);
                $isNew = ! $branch->exists;
                $changes = ActivityLogger::changes($branch);
                if ($isNew || $changes !== []) {
                    $branch->save();
                    $this->activity->record($isNew ? 'branch.created' : 'branch.updated', $branch, $isNew ? $branch->only(['name', 'code']) : $changes);
                }

                return $branch;
            });
        } catch (UniqueConstraintViolationException) {
            throw Refused::field('code', 'code_taken');
        }
    }
}
