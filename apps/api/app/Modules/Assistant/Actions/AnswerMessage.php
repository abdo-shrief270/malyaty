<?php

namespace App\Modules\Assistant\Actions;

use App\Modules\Ai\Support\AiFailed;
use App\Modules\Ai\Support\AiGateway;
use App\Modules\Ai\Support\AiReply;
use App\Modules\Ai\Support\AiRequest;
use App\Modules\Ai\Support\SpokenMoney;
use App\Modules\Assistant\Models\Message;
use App\Modules\Assistant\Models\Photo;
use App\Modules\Assistant\Models\ProposedAction;
use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Instructions;
use App\Modules\Assistant\Support\Members;
use App\Modules\Assistant\Support\ModelView;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\Toolbox;
use App\Modules\Assistant\Support\ToolInput;
use App\Modules\Assistant\Tools\ReceiptPhoto;
use App\Modules\Assistant\Tools\ShowAnswer;
use App\Modules\Currency\Support\ExchangeRates;
use Illuminate\Support\Facades\DB;

/**
 * Claude answers: it asks for tools until it knows enough, then writes, shows figures, or leaves cards to approve. What it
 * prepares is stored with the answer and at no other moment, so a failure on the way leaves nothing behind.
 */
final class AnswerMessage
{
    /** Calls to the model for one message. Two or three are usual. */
    private const int MAX_CALLS = 8;

    /** No new call after this many seconds: the job has eighty. */
    private const int LAST_CALL_AFTER = 40;

    private const int MAX_CARDS = 10;

    /** How much of the chat it reads again. */
    private const int HISTORY = 20;

    private const string PHOTO_NOT_SHOWN = '[The user sent a photo here. It is not shown to you again.]';

    /** @var array<string, array{tool: string, input: array<string, mixed>, card: Card}> */
    private array $cards = [];

    /** @var list<string> cards of earlier answers that a new one takes the place of */
    private array $replaced = [];

    /** The message with the photo that Claude sees: the newest there is in what it reads again. */
    private ?string $photo = null;

    /** Whether that photo came with the message that is answered now. */
    private bool $isPhotoNew = false;

    public function __construct(
        private readonly AiGateway $claude,
        private readonly Toolbox $tools,
        private readonly Instructions $instructions,
        private readonly PrepareAction $prepare,
        private readonly GiveUpMessage $giveUp,
        private readonly Members $members,
        private readonly ExchangeRates $rates,
        private readonly ModelView $view,
        private readonly SpokenMoney $money,
    ) {}

    public function handle(string $messageId, string $userId): void
    {
        $message = Message::query()->with('conversation')->whereKey($messageId)->where('status', Message::THINKING)->first();
        // The chat is deleted, or somebody gave up on it.
        if ($message === null || $message->conversation->user_id !== $userId) {
            return;
        }

        try {
            $isMember = $this->members->actAs($userId, function () use ($message, $userId): void {
                $this->converse($message, $userId);
            });
        } catch (AiFailed $e) {
            $this->giveUp->handle($messageId, $e->reason);

            return;
        }
        if (! $isMember) {
            $this->giveUp->handle($messageId, AiFailed::UNAVAILABLE);
        }
    }

    private function converse(Message $message, string $userId): void
    {
        $started = microtime(true);
        $workspace = $this->members->workspace();
        $api = InnerApi::for($message->conversation->user()->firstOrFail(), $workspace);
        $messages = $this->history($message, $this->instructions->context($message->conversation, $api));
        $definitions = $this->tools->definitions();

        for ($call = 0; $call < self::MAX_CALLS && microtime(true) - $started < self::LAST_CALL_AFTER; $call++) {
            if (! $this->isAwaited($message, $userId)) {
                return;
            }
            $reply = $this->claude->ask(new AiRequest('assistant', $userId, $workspace->id, Instructions::SYSTEM, $messages, $definitions));
            if ($reply->toolCalls === []) {
                $this->finish($message, ['content' => $reply->text]);

                return;
            }

            [$results, $end] = $this->run($message, $reply, $api);
            if ($end !== null) {
                $this->finish($message, $end);

                return;
            }
            // Sent back exactly as it came, as the API asks.
            $messages = [...$messages, ['role' => 'assistant', 'content' => $reply->content], ['role' => 'user', 'content' => $results]];
        }

        if ($this->cards === []) {
            throw new AiFailed(AiFailed::TOO_LONG);
        }
        $this->finish($message, []);
    }

    /**
     * False when it was deleted, also by taking the agreement back, or given up on. Nothing more goes to Claude then.
     *
     * @throws AiFailed for somebody who is no member any more
     */
    private function isAwaited(Message $message, string $userId): bool
    {
        if (! $this->members->isActive($userId)) {
            throw new AiFailed(AiFailed::UNAVAILABLE);
        }

        return Message::query()->whereKey($message->id)->where('status', Message::THINKING)->exists();
    }

    /**
     * @return array{list<array<string, mixed>>, array<string, mixed>|null} the results for Claude, and the answer when this was the end of it
     */
    private function run(Message $message, AiReply $reply, InnerApi $api): array
    {
        $results = [];
        $isEnd = true;
        $answer = $reply->text === '' ? [] : ['content' => $reply->text];

        foreach ($reply->toolCalls as $call) {
            try {
                if ($call['name'] === ShowAnswer::NAME) {
                    $answer = $this->figure($call['input']);
                    $result = 'Shown.';
                } elseif (($tool = $this->tools->reader($call['name'])) !== null) {
                    $isEnd = false;
                    $result = $this->view->json($tool->read(new ToolInput($call['input']), $api));
                } else {
                    $say = $this->propose($message, $call['name'], $call['input'], $api);
                    $answer = $say === null ? $answer : ['content' => $say, ...array_diff_key($answer, ['content' => true])];
                    $isEnd = $isEnd && ($call['input']['more_to_do'] ?? false) !== true;
                    $result = 'The card is shown to the user. Nothing is saved until they tap it.';
                }
                $results[] = ['type' => 'tool_result', 'toolUseID' => $call['id'], 'content' => $result];
            } catch (Refusal $e) {
                $isEnd = false;
                $results[] = ['type' => 'tool_result', 'toolUseID' => $call['id'], 'content' => (string) json_encode($e->error, JSON_UNESCAPED_UNICODE), 'isError' => true];
            }
        }

        return [$results, $isEnd ? $answer : null];
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws Refusal
     */
    private function propose(Message $message, string $name, array $input, InnerApi $api): ?string
    {
        $tool = $this->tools->writer($name) ?? throw Refusal::input('There is no such tool.');
        if (count($this->cards) >= self::MAX_CARDS) {
            throw Refusal::input('That is enough cards for one answer. Tell the user to approve these first and to ask for the rest then.');
        }
        $fields = new ToolInput($input);
        $say = $fields->text('say');
        $replaces = $fields->optionalId('replaces');
        $input = $tool->settle(array_diff_key($input, ['say' => true, 'replaces' => true, 'more_to_do' => true, ReceiptPhoto::MESSAGE => true]), $this->rates->today());
        if ($fields->flag('attach_photo') === true) {
            $input[ReceiptPhoto::MESSAGE] = $this->photoFor($message, $replaces) ?? throw Refusal::input('There is no photo to attach. Leave `attach_photo` out.');
        }

        $card = $this->prepare->handle($tool, $input, $api);
        // The same twice is a slip, not a wish.
        $this->cards[hash('sha256', $name.json_encode($input))] = ['tool' => $name, 'input' => $input, 'card' => $card];
        if ($replaces !== null) {
            $this->replaced[] = $replaces;
        }

        return $say;
    }

    /** A card that is corrected keeps the photo it was made from, unless a new one came with the correction. */
    private function photoFor(Message $message, ?string $replaces): ?string
    {
        $old = $replaces === null || $this->isPhotoNew ? null
            : ProposedAction::query()->whereKey($replaces)->whereIn('message_id', $message->conversation->messages()->select('id'))->first();

        return $old->input[ReceiptPhoto::MESSAGE] ?? $this->photo;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function figure(array $input): array
    {
        $text = fn (mixed $value, int $max): ?string => is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, $max) : null;
        $say = $text($input['say'] ?? null, 2000) ?? throw Refusal::input('`say` is missing.');

        $rows = [];
        foreach (array_slice(is_array($input['rows'] ?? null) ? $input['rows'] : [], 0, 8) as $row) {
            $amount = is_array($row) ? $this->money->parse($row['amount'] ?? null, $row['currency'] ?? null) : null;
            $label = is_array($row) ? $text($row['label'] ?? null, 100) : null;
            if ($amount === null || $label === null) {
                throw Refusal::input('Each of `rows` needs a `label`, and an `amount` such as "1980.00" with its `currency`.');
            }
            $rows[] = ['label' => $label, 'detail' => $text($row['detail'] ?? null, 100), 'amount' => $amount->toArray()];
        }
        $total = $this->money->parse($input['amount'] ?? null, $input['currency'] ?? null);
        $suggestions = array_values(array_filter(array_map(fn (mixed $one) => $text($one, 100), array_slice(is_array($input['suggestions'] ?? null) ? $input['suggestions'] : [], 0, 3))));

        return [
            'content' => $say,
            'figure' => $total === null && $rows === [] ? null : ['title' => $text($input['title'] ?? null, 100) ?? '', 'amount' => $total?->toArray(), 'rows' => $rows],
            'suggestions' => $suggestions,
        ];
    }

    /** @param  array<string, mixed>  $answer */
    private function finish(Message $message, array $answer): void
    {
        DB::transaction(function () use ($message, $answer): void {
            // Both can have changed while Claude was busy.
            Message::query()->whereKey($message->id)->lockForUpdate()->first(['id']);
            if (! $this->isAwaited($message, $message->conversation->user_id)) {
                return;
            }
            $content = trim((string) ($answer['content'] ?? ''));
            $message->update([...$answer, 'status' => Message::DONE, 'content' => $content !== '' ? $content : trans_choice('assistant::chat.here_it_is', max(1, count($this->cards)))]);

            foreach ($this->cards as $card) {
                $message->actions()->create(['tool' => $card['tool'], 'input' => $card['input'], 'card' => $card['card']->toArray(), 'status' => ProposedAction::PROPOSED]);
            }
            if ($this->replaced !== []) {
                ProposedAction::query()->whereKey($this->replaced)->where('status', ProposedAction::PROPOSED)
                    ->whereIn('message_id', $message->conversation->messages()->select('id'))
                    ->update(['status' => ProposedAction::DISMISSED, 'decided_at' => now()]);
            }
        });
    }

    /**
     * The chat as plain text, with what is true now before the last message. A photo costs as much as many messages, so only
     * the newest is sent again.
     *
     * @return list<array<string, mixed>>
     */
    private function history(Message $message, string $context): array
    {
        $earlier = Message::query()->where('conversation_id', $message->conversation_id)->where('id', '<', $message->id)->where('status', Message::DONE)
            ->withExists('photo')->orderByDesc('id')->limit(self::HISTORY)->get()->reverse()->values();
        // The API wants a user first.
        $earlier = $earlier->skipUntil(fn (Message $one) => $one->role === Message::USER)->values();
        $last = $earlier->last();
        $newest = $earlier->last(fn (Message $one) => $one->photo_exists === true);
        $photo = $newest === null ? null : Photo::query()->find($newest->id);
        $this->photo = $photo?->message_id;
        $this->isPhotoNew = $photo !== null && $photo->message_id === $last?->id;

        $messages = $earlier->map(fn (Message $one): array => ['role' => $one->role, 'content' => self::said($one, $photo)])->all();
        $said = array_pop($messages)['content'] ?? '';

        return [...$messages, ['role' => 'user', 'content' => [['type' => 'text', 'text' => $context], ...(is_array($said) ? $said : [['type' => 'text', 'text' => $said]])]]];
    }

    /** @return string|list<array<string, mixed>> */
    private static function said(Message $message, ?Photo $photo): string|array
    {
        if ($photo !== null && $photo->message_id === $message->id) {
            return [
                ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => $photo->mime, 'data' => base64_encode($photo->bytes)]],
                ...($message->content === '' ? [] : [['type' => 'text', 'text' => $message->content]]),
            ];
        }

        // Without words and without a photo it had one, which is not kept any more. The API takes no empty text.
        return $message->photo_exists === true || $message->content === '' ? trim(self::PHOTO_NOT_SHOWN."\n".$message->content) : $message->content;
    }
}
