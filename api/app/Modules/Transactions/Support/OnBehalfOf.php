<?php

namespace App\Modules\Transactions\Support;

use App\Modules\Kernel\Tenancy\WorkspaceContext;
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
 * member gets no permissions by it. The Actions here check none; one of another module that does says no.
 */
final class OnBehalfOf
{
    public function __construct(private readonly WorkspaceContext $context) {}

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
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

        return $this->context->runAs($this->context->requireWorkspace(), function () use ($userId, $callback) {
            $this->context->actingAs($userId, 'on_behalf_of', []);

            return $callback();
        });
    }
}
