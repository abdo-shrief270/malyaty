<?php

namespace App\Modules\Assistant\Actions;

use App\Modules\Ai\Support\AiConsents;
use App\Modules\Assistant\Jobs\AnswerMessageJob;
use App\Modules\Assistant\Models\Conversation;
use App\Modules\Assistant\Models\Message;
use App\Modules\Assistant\Support\PhotoFile;
use App\Modules\Kernel\Entitlements\Quota;
use App\Modules\Kernel\Http\Errors\ApiException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use SplFileInfo;

/**
 * The member writes: in a chat of theirs, or in a new one. Claude answers in a job, and the client looks for the answer. One
 * message is one credit, given back when no answer comes. Nothing for the activity log: a chat is the member's own and
 * changes nothing. What they approve in it is logged by the module that does it, and by ConfirmAction.
 *
 * The same `Idempotency-Key` again answers with the chat as it is now. The message keeps the key, instead of the middleware
 * that keeps a copy of every response for a day: a chat that is deleted has to be gone.
 */
final class SendMessage
{
    public function __construct(private readonly AiConsents $consents, private readonly Quota $quota) {}

    public function handle(string $userId, ?Conversation $conversation, string $text, ?string $key = null, ?SplFileInfo $photo = null): Conversation
    {
        $this->consents->ensure($userId);
        $key = $key === null ? null : hash('sha256', implode('|', [$userId, $conversation->id ?? 'new', $key]));
        // Before the transaction: it takes a moment.
        $photo = $photo === null ? null : [
            'mime' => PhotoFile::MIME, 'bytes' => PhotoFile::clean($photo->getPathname()), 'source_hash' => (string) hash_file('sha256', $photo->getPathname()),
        ];

        try {
            [$conversation, $answer] = $this->save($userId, $conversation, $text, $key, $photo);
        } catch (UniqueConstraintViolationException $e) {
            // The same request came twice at once, and the other one was first.
            return $this->sentBefore($key, $text, $photo) ?? throw $e;
        }
        if ($answer !== null) {
            AnswerMessageJob::dispatch($answer->id, $userId, app()->getLocale())->afterCommit();
        }

        return $conversation;
    }

    /**
     * @param  array{mime: string, bytes: string, source_hash: string}|null  $photo
     * @return array{Conversation, Message|null} the chat, and the answer to write unless this was sent before
     */
    private function save(string $userId, ?Conversation $conversation, string $text, ?string $key, ?array $photo): array
    {
        return DB::transaction(function () use ($userId, $conversation, $text, $key, $photo): array {
            if ($conversation !== null) {
                // Two messages at once take turns.
                $conversation = Conversation::query()->of($userId)->lockForUpdate()->findOrFail($conversation->id);
            }
            $before = $this->sentBefore($key, $text, $photo);
            if ($before !== null) {
                return [$before, null];
            }

            if ($conversation === null) {
                $conversation = Conversation::query()->create(['user_id' => $userId, 'title' => self::title($text), 'last_message_at' => now()]);
            } else {
                $this->checkOpen($conversation);
                $conversation->update(['last_message_at' => now()]);
            }
            $this->quota->consume('ai_credits');

            $message = $conversation->messages()->create(['role' => Message::USER, 'content' => $text, 'status' => Message::DONE, 'idempotency_key' => $key]);
            if ($photo !== null) {
                $message->photo()->create($photo);
            }

            return [$conversation, $conversation->messages()->create(['role' => Message::ASSISTANT, 'content' => '', 'status' => Message::THINKING])];
        });
    }

    /** @param  array{mime: string, bytes: string, source_hash: string}|null  $photo */
    private function sentBefore(?string $key, string $text, ?array $photo): ?Conversation
    {
        $message = $key === null ? null : Message::query()->with('conversation')->where('idempotency_key', $key)->first();
        if ($message !== null && ($message->content !== $text || $message->photo()->value('source_hash') !== ($photo['source_hash'] ?? null))) {
            throw ApiException::unprocessable('idempotency_key_reused');
        }

        return $message?->conversation;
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
        if ($line === '') {
            return (string) __('assistant::chat.photo');
        }

        return mb_strlen($line) > 80 ? rtrim(mb_substr($line, 0, 79)).'…' : $line;
    }
}
