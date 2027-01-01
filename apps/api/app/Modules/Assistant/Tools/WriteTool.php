<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Accounts\Models\Account;
use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\Workspace;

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

    /**
     * Takes the workspace's row until the transaction ends, for a tool that may switch a module on. Every row that is written shares
     * that one, so it has to be taken before the first (AutoEnableModules), and after any row that others hold while they write.
     */
    final protected static function holdWorkspace(): void
    {
        Workspace::query()->lockForUpdate()->findOrFail(app(WorkspaceContext::class)->requireId());
    }

    /** Whoever deletes a contact holds it while they write, so it comes before the workspace. Whether it is there is for the API to say. */
    final protected static function holdContact(string $id): void
    {
        Contact::query()->whereKey($id)->lock('for key share')->first(['id']);
    }

    /**
     * The turn of Budgets, before the plan is read. Not the whole row as above: whoever deletes a category or a project holds it and then
     * writes, and this would keep them waiting while it waits for them.
     */
    final protected static function holdPlan(): void
    {
        Workspace::query()->lock('for no key update')->findOrFail(app(WorkspaceContext::class)->requireId());
    }

    /** As CreditCards holds one while it writes: before the settings of a card are read, which are then written as a whole. Whether it is there is for the API to say. */
    final protected static function holdAccount(string $id): void
    {
        Account::query()->whereKey($id)->lock('for no key update')->first(['id']);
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
