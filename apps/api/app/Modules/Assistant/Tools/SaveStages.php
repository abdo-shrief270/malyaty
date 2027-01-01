<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;

/** The stages of a project, which are its milestones in the API. */
final class SaveStages extends WriteTool
{
    public function name(): string
    {
        return 'save_stages';
    }

    public function description(): string
    {
        return 'Prepares stages of a project that is saved: parts of the work with a price of their own. Adds them, changes them, says that one is done so that the client owes it now, or removes them. All of them in one call. To ask for a stage with an invoice, use `save_invoice` instead of `ask`.';
    }

    protected function module(): string
    {
        return 'projects';
    }

    protected function permissions(): array
    {
        return ['projects.update'];
    }

    protected function fields(): array
    {
        return [
            'project_id' => self::text('From `list_projects`.'),
            'stages' => ['type' => 'array', 'maxItems' => 20, 'description' => 'Only those that are new or change.', 'items' => ['type' => 'object', 'properties' => [
                'stage_id' => self::text('The one to change, from `list_projects` with `project_id`. Leave it out for a new one, which needs title and amount.'),
                'title' => self::text('What is done in it, in a few words.'),
                'amount' => self::amount('Its price, in the currency of the project.'),
                'due_on' => self::day('The day it is planned for or should be paid. Empty to remove it.'),
                'step' => self::choice(['ask', 'take_back', 'remove'], '`ask`: the client owes it from now on, without an invoice. `take_back` undoes that while nothing is paid. `remove` deletes one that is only planned.'),
            ]]],
        ];
    }

    protected function required(): array
    {
        return ['project_id', 'stages'];
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        $project = $api->get('projects/'.$input->id('project_id'))['data'];
        $known = array_column($project['milestones'], null, 'id');
        $wanted = is_array($input->values['stages'] ?? null) ? array_values($input->values['stages']) : [];

        $steps = $lines = [];
        foreach ($wanted as $values) {
            $stage = new ToolInput(is_array($values) ? $values : []);
            $steps[] = $stage->text('step');
            $id = $stage->optionalId('stage_id');
            $before = $id === null ? null : ($known[$id] ?? throw Refusal::input('A `stage_id` is not one of this project.'));
            $after = $this->change($stage, $before, $project, $api);
            if ($id !== null) {
                $known[$id] = $after;
            }
            $lines[] = [$before, $after];
        }
        if ($lines === []) {
            throw Refusal::input('`stages` is missing.');
        }

        $isRemoval = array_all($steps, fn (?string $step) => $step === 'remove');
        $card = Card::of($isRemoval ? 'delete_stages' : 'stages', $isRemoval ? 'trash-2' : 'flag')->for($project['name'])->links('project', $project['id'])
            ->amount(count($lines) === 1 ? $lines[0][1]['amount'] : null)->row('project', $project['name']);
        foreach ($lines as [$before, $after]) {
            self::describe($card, $before, $after);
        }

        return match (true) {
            $isRemoval => $card->danger('gone'),
            in_array('ask', $steps, true) => $card->note('stage_owed'),
            default => $card,
        };
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>  $project
     * @return array<string, mixed> the stage as it is then
     */
    private function change(ToolInput $stage, ?array $before, array $project, InnerApi $api): array
    {
        $path = "projects/{$project['id']}/milestones";
        $step = $stage->text('step');
        if ($step === 'remove') {
            $api->ask('DELETE', $path.'/'.$stage->id('stage_id'));

            return [...($before ?? []), 'status' => 'removed'];
        }

        $fields = $stage->only('title', 'due_on');
        if ($stage->has('amount')) {
            $fields['amount'] = $stage->money('amount', $project['currency']);
        }
        if ($before === null || $fields !== []) {
            $after = $api->ask($before === null ? 'POST' : 'PATCH', $before === null ? $path : "{$path}/{$before['id']}", $fields)['data'];
        }
        $after ??= $before;
        if ($step !== null) {
            $route = ['ask' => 'due', 'take_back' => 'undo'][$step] ?? throw Refusal::input('`step` is not one of these.');
            $after = $api->ask('POST', "{$path}/{$after['id']}/{$route}")['data'];
        }

        return array_diff_key($after, ['can' => true]) !== array_diff_key($before ?? [], ['can' => true]) ? $after : throw Refusal::input('Nothing would change for one of the stages: it is like that already. Leave it out.');
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>  $after
     */
    private static function describe(Card $card, ?array $before, array $after): void
    {
        // Its name stands there also when it stays: the lines under it belong to it.
        $card->row('stage', $after['title'], was: $before === null || $before['title'] === $after['title'] ? null : $before['title']);
        if ($before === null || $after['status'] === 'removed') {
            $card->row('price', $after['amount'], 'money')->row('due_on', $after['due_on'], 'date');
        } else {
            $card->change('price', $before['amount'], $after['amount'], 'money')->change('due_on', $before['due_on'], $after['due_on'], 'date');
        }
        $card->change('stage_state', $before['status'] ?? 'planned', $after['status'], 'choice');
    }
}
