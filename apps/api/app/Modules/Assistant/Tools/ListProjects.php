<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;
use App\Modules\Kernel\Money\Money;

final class ListProjects extends ReadTool
{
    public function name(): string
    {
        return 'list_projects';
    }

    public function description(): string
    {
        return 'Work for clients, with the price, what was asked for, paid, still open and late, and `left_to_ask_for`. With `project_id`, one project with its stages. `earned` is what came in and was spent, for that project or for all of them. Stages are `planned`, then `due` or `invoiced`, then `paid`. What is left to ask for of work by the hour is in `list_time`.';
    }

    protected function module(): string
    {
        return 'projects';
    }

    protected function permissions(): array
    {
        return ['projects.view'];
    }

    protected function fields(): array
    {
        return [
            'project_id' => self::text('Only this one, with its stages.'),
            'search' => self::text('A part of its name or of the client\'s.'),
            'status' => self::choice(['lead', 'active', 'paused', 'done', 'cancelled'], '`lead` has not started.'),
            'contact_id' => self::text('Only for this client.'),
            'cursor' => self::text('`next_cursor` of the answer before, for more of the same.'),
        ];
    }

    public function read(ToolInput $input, InnerApi $api): array
    {
        $id = $input->optionalId('project_id');
        if ($id !== null) {
            return ['data' => self::withRest($api->get("projects/{$id}")['data']), 'earned' => self::earned($api, "projects/{$id}/profitability")];
        }

        $filter = $input->only('search', 'status', 'contact_id');
        $answer = $api->get('projects', ['limit' => 30, 'filter' => $filter, ...$input->only('cursor')]);
        $answer['data'] = array_map(self::withRest(...), $answer['data']);
        // It is counted for a client, not for a status or a search.
        if (array_diff_key($filter, ['contact_id' => true]) === [] && ! $input->has('cursor')) {
            $answer['earned'] = self::earned($api, 'projects/profitability', ['filter' => $filter]);
        }

        return $answer;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>|null null for a member who does not see transactions
     */
    private static function earned(InnerApi $api, string $path, array $query = []): ?array
    {
        try {
            return $api->get($path, $query)['data'];
        } catch (Refusal $e) {
            return $e->status === 403 ? null : throw $e;
        }
    }

    /**
     * What the project's page says is still to come: its planned stages, or what is left of the price.
     *
     * @param  array<string, mixed>  $project
     * @return array<string, mixed>
     */
    private static function withRest(array $project): array
    {
        if ($project['milestone_counts']['total'] > 0) {
            $project['left_to_ask_for'] = $project['amounts']['planned'];
        } elseif ($project['contract_amount'] !== null) {
            $rest = Money::fromArray($project['contract_amount'])->minus(Money::fromArray($project['amounts']['billed']));
            $project['left_to_ask_for'] = ($rest->isPositive() ? $rest : Money::zero($rest->currency))->toArray();
        }

        return $project;
    }
}
