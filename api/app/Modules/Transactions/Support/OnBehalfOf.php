<?php

namespace App\Modules\Transactions\Support;

use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\WorkspaceMember;
use Closure;
use LogicException;

/**
 * For jobs, where nobody acts: runs the callback for a member, so that what it records is theirs and their private accounts
 * are within reach.
 *
 *     $this->onBehalfOf->run($item->created_by, fn () => $this->create->handle([... , 'source' => 'scheduled']));
 *
 * Give it the owner of the private account, or whoever set up the thing that is running now. With null, or without this
 * class, nobody acts: only shared accounts can be used, and the transaction belongs to nobody (`created_by` is null). The
 * member gets no permissions by it. Somebody who left the workspace meanwhile, or is suspended, answers NotAMember: catch it
 * where a job can stop what they set up, or record it for nobody. The Actions here check none; one of another module that does says no.
 */
final class OnBehalfOf
{
    public function __construct(private readonly WorkspaceContext $context) {}

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     *
     * @throws NotAMember
     */
    public function run(?string $userId, Closure $callback): mixed
    {
        $acting = $this->context->userId();
        if ($userId === null || $userId === $acting) {
            return $callback();
        }
        if ($acting !== null) {
            throw new LogicException('A member acts here already, and nobody acts for somebody else in a request.');
        }
        $workspace = $this->context->requireWorkspace();
        if (! WorkspaceMember::query()->where('user_id', $userId)->where('status', WorkspaceMember::ACTIVE)->exists()) {
            throw new NotAMember($userId, $workspace->workspaceId());
        }

        return $this->context->runAs($workspace, function () use ($userId, $callback) {
            $this->context->actingAs($userId, 'on_behalf_of', []);

            return $callback();
        });
    }
}
