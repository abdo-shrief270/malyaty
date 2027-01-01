<?php

namespace App\Modules\Assistant\Jobs;

use App\Modules\Ai\Support\AiFailed;
use App\Modules\Assistant\Actions\AnswerMessage;
use App\Modules\Assistant\Actions\GiveUpMessage;

/** Claude answers a message. */
final class AnswerMessageJob extends ClaudeJob
{
    public function __construct(public readonly string $messageId, string $userId, string $language)
    {
        parent::__construct($userId, $language);
    }

    protected function write(): void
    {
        app(AnswerMessage::class)->handle($this->messageId, $this->userId);
    }

    protected function giveUp(): void
    {
        app(GiveUpMessage::class)->handle($this->messageId, AiFailed::UNAVAILABLE);
    }
}
