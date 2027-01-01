<?php

namespace App\Modules\Assistant\Jobs;

use App\Modules\Kernel\Concerns\WorkspaceAware;
use App\Modules\Kernel\Queue\GoesStale;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Kernel\Tenancy\WorkspaceResolver;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Claude writes something for a member who waits for it. Once: a second try could cost twice. */
abstract class ClaudeJob implements GoesStale, ShouldQueue
{
    use Queueable;
    use WorkspaceAware;

    public int $tries = 1;

    /** Below `retry_after` of the queue, or another worker would start it again meanwhile. */
    public int $timeout = 80;

    public function __construct(public readonly string $userId, public readonly string $language)
    {
        $this->captureWorkspace();
    }

    /** The credit is back and the person was told that no answer came. They ask again themselves. */
    public static function freshFor(): int
    {
        return 0;
    }

    abstract protected function write(): void;

    /** Nothing came: the credit goes back. */
    abstract protected function giveUp(): void;

    final public function handle(): void
    {
        $before = app()->getLocale();
        app()->setLocale($this->language);
        try {
            $this->write();
        } finally {
            app()->setLocale($before);
        }
    }

    /** Also when the worker stopped it for taking too long. */
    final public function failed(?Throwable $e): void
    {
        $workspace = app(WorkspaceResolver::class)->find($this->workspaceId);
        if ($workspace !== null) {
            app(WorkspaceContext::class)->runAs($workspace, fn () => $this->giveUp());
        }
    }
}
