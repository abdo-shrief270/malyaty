<?php

namespace App\Modules\Assistant\Support;

use RuntimeException;

/**
 * Why a tool did nothing: what the API answered, or what is wrong with the input. Claude reads it and asks again or says so.
 */
final class Refusal extends RuntimeException
{
    /** @param  array<string, mixed>  $error  `code`, `message` and `details`, as in the API */
    public function __construct(public readonly int $status, public readonly array $error)
    {
        parent::__construct(is_string($error['message'] ?? null) ? $error['message'] : 'Refused.');
    }

    /** About the input, in English: only Claude reads it. */
    public static function input(string $message): self
    {
        return new self(422, ['code' => 'invalid_input', 'message' => $message]);
    }

    /** Whether the member may not see it, or its feature is off or paused: for who only wanted to say more with it, and can do without. */
    public function isOutOfReach(): bool
    {
        return $this->status === 403 || ($this->error['code'] ?? null) === 'module_paused';
    }

    /** What a person can be told: the first thing that is wrong with a field, or the message. */
    public function toPeople(): string
    {
        $fields = $this->error['details']['fields'] ?? null;
        $first = is_array($fields) && $fields !== [] ? array_first($fields) : null;

        return is_array($first) && is_string($first[0] ?? null) ? $first[0] : $this->getMessage();
    }
}
