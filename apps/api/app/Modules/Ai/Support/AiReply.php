<?php

namespace App\Modules\Ai\Support;

/** What the model answered. A refusal and a cut-off answer never get here: they are an AiFailed. */
final readonly class AiReply
{
    /**
     * @param  list<object>  $content  the blocks as they came, to send back unchanged in the same exchange
     * @param  list<array{id: string, name: string, input: array<string, mixed>}>  $toolCalls  what it wants to be run, only when that is why it stopped
     */
    public function __construct(public string $text, public array $content, public array $toolCalls) {}

    /** @return array<string, mixed>|null the answer to a request with a schema */
    public function json(): ?array
    {
        $data = json_decode($this->text, true);

        return is_array($data) ? $data : null;
    }
}
