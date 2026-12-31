<?php

namespace App\Modules\Assistant\Actions;

use App\Modules\Ai\Support\AiConsents;
use App\Modules\Assistant\Jobs\AnswerMessageJob;
use App\Modules\Assistant\Models\Conversation;
use App\Modules\Assistant\Models\Message;
use App\Modules\Kernel\Entitlements\Quota;
use App\Modules\Kernel\Http\Errors\ApiException;
use Illuminate\Support\Facades\DB;

/**
 * The member writes: in a chat of theirs, or in a new one. Claude answers in a job, and the client looks for the answer. One
 * message is one credit, given back when no answer comes. Nothing for the activity log: a chat is the member's own and
 * changes nothing. What they approve in it is logged by the module that does it, and by ConfirmAction.
 */
final class SendMessage
{
    public function __construct(private readonly AiConsents $consents, private readonly Quota $quota) {}

    public function handle(string $userId, ?Conversation $conversation, string $text): Conversation
    {
        $this->consents->ensure($userId);

        [$conversation, $answer] = DB::transaction(function () use ($userId, $conversation, $text): array {
            if ($conversation === null) {
                $conversation = Conversation::query()->create(['user_id' => $userId, 'title' => self::title($text), 'last_message_at' => now()]);
            } else {
                // Two messages at once take turns.
                $conversation = Conversation::query()->of($userId)->lockForUpdate()->findOrFail($conversation->id);
                $this->checkOpen($conversation);
                $conversation->update(['last_message_at' => now()]);
            }
            $this->quota->consume('ai_credits');

            $conversation->messages()->create(['role' => Message::USER, 'content' => $text, 'status' => Message::DONE]);

            return [$conversation, $conversation->messages()->create(['role' => Message::ASSISTANT, 'content' => '', 'status' => Message::THINKING])];
        });

        AnswerMessageJob::dispatch($answer->id, $userId, app()->getLocale())->afterCommit();

        return $conversation;
    }

    private function checkOpen(Conversation $conversation): void
    {
        $last = $conversation->messages()->orderByDesc('id')->first();
        if ($last?->isThinking() === true) {
            throw ApiException::conflict('assistant_busy', (string) __('assistant::errors.assistant_busy'));
        }
        if ($conversation->messages()->where('role', Message::USER)->count() >= Conversation::MAX_MESSAGES) {
            throw ApiException::conflict('conversation_full', (string) __('assistant::errors.conversation_full'));
        }
    }

    private static function title(string $text): string
    {
        $line = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($line) > 80 ? rtrim(mb_substr($line, 0, 79)).'…' : $line;
    }
}
