<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;

/**
 * Changes something, only when the member approves it. perform() runs twice: once when Claude asks for it, in a transaction
 * that is rolled back, to see whether it works and to make the card, and once when the member taps it. When the second card
 * says something else than the one they saw, that is rolled back too. So perform() does all it does through InnerApi, sends
 * nothing out of the database, and puts everything that is about to happen on the card.
 */
abstract class WriteTool extends Tool
{
    /** @throws Refusal */
    abstract public function perform(ToolInput $input, InnerApi $api): Card;

    /**
     * What is left open and would be another thing later, such as "today", written down before it is tried.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function settle(array $input, string $today): array
    {
        return $input;
    }

    /** Switching a module takes the workspace's row for itself, which has to happen before any other row: see AutoEnableModules. */
    public function switchesModules(): bool
    {
        return false;
    }

    public function definition(): array
    {
        $definition = parent::definition();
        $definition['inputSchema']['properties'] += [
            'say' => self::text('One short sentence to show above the card, in the user\'s language. It asks whether to save, or says what you assumed. It never says that it is done.'),
            'replaces' => self::text('The id of the open card this one is a corrected version of. That card is taken away.'),
            'more_to_do' => self::flag('True when you still need another tool after this one to do what the user asked.'),
        ];

        return $definition;
    }
}
