<?php

namespace App\Modules\Assistant\Actions;

use App\Modules\Assistant\Models\Insight;
use App\Modules\Assistant\Models\Message;
use App\Modules\Auth\Models\User;
use App\Modules\Feedback\Actions\SendFeedback;
use App\Modules\Feedback\Models\FeedbackItem;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * Tells us that something Claude wrote is offensive or wrong. Claude's words go along, because nobody here can read a chat; what
 * the member wrote before it does not. It is a message to us like any other (`Feedback`): the member sees it there and can take it
 * back, and that row is the record of it.
 */
final class ReportAnswer
{
    public const array REASONS = ['offensive', 'wrong', 'other'];

    public const int NOTE_MAX = 500;

    /** What a message to us may be long. */
    private const int MAX = 2000;

    public function __construct(private readonly WorkspaceContext $context, private readonly SendFeedback $send) {}

    /**
     * @param  array{message_id?: string|null, month?: string|null, reason: string, note?: string|null}  $data  one of the first two
     *
     * @throws ModelNotFoundException for what is not their own, or is no answer
     */
    public function handle(User $user, array $data, string $platform): FeedbackItem
    {
        $words = isset($data['message_id']) ? $this->answer($user, $data['message_id']) : $this->insight($user, $data['month'] ?? '');
        $note = trim($data['note'] ?? '');
        $body = ($note === '' ? '' : $note."\n\n").__('assistant::chat.report.claude_wrote')."\n".preg_replace('/[^\P{Cc}\n]/u', ' ', $words);

        return $this->send->handle($user, [
            'kind' => 'bug',
            'title' => __('assistant::chat.report.'.$data['reason']),
            'body' => Str::limit($body, self::MAX - 1, '…'),
            'page' => isset($data['message_id']) ? '/app/assistant' : '/app',
            'workspace_id' => $this->context->requireId(),
        ], $platform, app()->getLocale());
    }

    private function answer(User $user, string $id): string
    {
        return Message::query()->where('role', Message::ASSISTANT)->where('content', '<>', '')
            ->whereHas('conversation', fn (Builder $conversation) => $conversation->where('user_id', $user->id))
            ->findOrFail(Str::lower($id))->content;
    }

    private function insight(User $user, string $month): string
    {
        $insight = Insight::query()->of($user->id)->where('month', $month)->where('status', Insight::DONE)->firstOrFail();

        return implode("\n", [(string) $insight->headline, ...array_map(fn (array $point): string => "{$point['title']}: {$point['text']}", $insight->points ?? [])]);
    }
}
