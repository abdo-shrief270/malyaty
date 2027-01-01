<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;
use App\Modules\Entitlements\Support\WorkspaceEntitlements;
use App\Modules\Kernel\Tenancy\WorkspaceContext;

final class SaveScenario extends WriteTool
{
    public function name(): string
    {
        return 'save_scenario';
    }

    public function description(): string
    {
        return 'Prepares keeping what was tried with `what_if`, when the user asks for that, or a change of one that was kept. Only the user sees it, and nothing is bought or recorded. A new one needs name and changes.';
    }

    protected function module(): string
    {
        return 'planning';
    }

    protected function permissions(): array
    {
        return ['planning.create', 'planning.update'];
    }

    public function isOffered(WorkspaceContext $context, WorkspaceEntitlements $entitlements): bool
    {
        return parent::isOffered($context, $entitlements) && AheadView::mayRead($context);
    }

    protected function fields(): array
    {
        return [
            'scenario_id' => self::text('The one to change, from `what_if`. Leave it out for a new one.'),
            'name' => self::text('What it tries, in a few words.'),
            'changes' => ['type' => 'array', 'maxItems' => 20, 'items' => ['type' => 'object'], 'description' => 'Exactly as in `what_if`. They take the place of all that were there, so name those that stay too.'],
        ];
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        $id = $input->optionalId('scenario_id');
        $before = $id === null ? null : $api->get("scenarios/{$id}")['data'];
        $fields = $input->only('name');
        if ($id === null || $input->has('changes')) {
            $fields['adjustments'] = ScenarioChanges::read($input, $api);
        }
        $after = $api->ask($id === null ? 'POST' : 'PATCH', $id === null ? 'scenarios' : "scenarios/{$id}", $fields)['data'];

        $card = Card::of($id === null ? 'new_scenario' : 'change_scenario', $id === null ? 'flask-conical' : 'pencil')->for($after['name'])->note('only_a_try')->links('scenario', $after['id'])
            ->change('name', $before['name'] ?? null, $after['name']);
        ScenarioChanges::rows($card, $before, $after);
        if ($before === null) {
            $card->row('visibility', 'private', 'choice');
        }

        return $card->hasRows() ? $card : throw Refusal::input('Nothing would change: it is like that already.');
    }
}
