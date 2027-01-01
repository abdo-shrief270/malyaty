<?php

namespace App\Modules\Assistant\Jobs;

use App\Modules\Ai\Support\AiFailed;
use App\Modules\Assistant\Actions\AnswerMessage;
use App\Modules\Assistant\Actions\GiveUpMessage;
use App\Modules\Kernel\Concerns\WorkspaceAware;
use App\Modules\Kernel\Queue\GoesStale;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Kernel\Tenancy\WorkspaceResolver;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Claude answers a message. Once: a second try could cost twice, and somebody is waiting. */
final class AnswerMessageJob implements GoesStale, ShouldQueue
{
    use Queueable;
    use WorkspaceAware;

    public int $tries = 1;

    /** Below `retry_after` of the queue, or another worker would start it again meanwhile. */
    public int $timeout = 80;

    public function __construct(public readonly string $messageId, public readonly string $userId, public readonly string $language)
    {
        $this->captureWorkspace();
    }

    /** The credit is back and the person was told that no answer came. They ask again themselves. */
    public static function freshFor(): int
    {
        return 0;
    }

    public function handle(AnswerMessage $answer): void
    {
        $before = app()->getLocale();
        app()->setLocale($this->language);
        try {
            $answer->handle($this->messageId, $this->userId);
        } finally {
            app()->setLocale($before);
        }
    }

    /** Also when the worker stopped it for taking too long. */
    public function failed(?Throwable $e): void
    {
        $workspace = app(WorkspaceResolver::class)->find($this->workspaceId);
        if ($workspace !== null) {
            app(WorkspaceContext::class)->runAs($workspace, fn () => app(GiveUpMessage::class)->handle($this->messageId, AiFailed::UNAVAILABLE));
        }
    }
}
