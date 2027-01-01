<?php

namespace App\Modules\Assistant\Jobs;

use App\Modules\Ai\Support\AiFailed;
use App\Modules\Assistant\Actions\GiveUpInsight;
use App\Modules\Assistant\Actions\WriteInsight;

/** Claude looks at a month. */
final class WriteInsightJob extends ClaudeJob
{
    public function __construct(public readonly string $askId, string $userId, string $language)
    {
        parent::__construct($userId, $language);
    }

    protected function write(): void
    {
        app(WriteInsight::class)->handle($this->askId, $this->userId);
    }

    protected function giveUp(): void
    {
        app(GiveUpInsight::class)->handle($this->askId, AiFailed::UNAVAILABLE);
    }
}
