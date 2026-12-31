<?php

namespace App\Modules\Ai\Support;

/** One question to the model, in the shapes of the Claude Messages API. */
final readonly class AiRequest
{
    /**
     * @param  string  $kind  what it is for, for `ai_jobs.kind`: one of Models\AiJob::KINDS
     * @param  string  $system  the same for every request of a kind, so that it is read from the cache
     * @param  list<array<string, mixed>>  $messages
     * @param  list<array{name: string, description: string, inputSchema: array<string, mixed>}>  $tools
     * @param  array<string, mixed>|null  $schema  a JSON schema the answer has to fit
     */
    public function __construct(
        public string $kind,
        public string $userId,
        public ?string $workspaceId,
        public string $system,
        public array $messages,
        public array $tools = [],
        public ?array $schema = null,
    ) {}
}
