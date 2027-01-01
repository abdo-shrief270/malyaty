<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;

final class SaveGoal extends WriteTool
{
    public function name(): string
    {
        return 'save_goal';
    }

    public function description(): string
    {
        return 'Prepares something to save for, or a change of one when `goal_id` is passed. A new one needs name and target. Everybody in the workspace sees goals. What is saved already is added with `put_aside` once it is there.';
    }

    protected function module(): string
    {
        return 'goals';
    }

    protected function permissions(): array
    {
        return ['goals.create', 'goals.update'];
    }

    protected function fields(): array
    {
        return [
            'goal_id' => self::text('The one to change, from `list_goals`. Leave it out for a new one.'),
            'name' => self::text('What it is for, in a few words.'),
            'target' => self::amount('How much is needed in all.'),
            'currency' => self::text('ISO 4217 code, with `target`. The base currency when left out.'),
            'target_on' => self::day('When it is needed, when the user says it. Empty to remove it.'),
            'account_id' => self::text('The account the money is kept in, when the user says it. Not one with `is_private`. Empty to remove it.'),
            'is_archived' => self::flag('True to put it away, false to bring it back. Only for one that is there.'),
        ];
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        $id = $input->optionalId('goal_id');
        $before = $id === null ? null : $api->get("goals/{$id}")['data'];
        $fields = $input->only('name', 'target_on', 'account_id', ...($id === null ? [] : ['is_archived']));
        if ($input->has('target')) {
            $fields['target'] = $input->money('target', $input->text('currency') ?? $before['target']['currency'] ?? $api->get('me/capabilities')['workspace']['base_currency']);
        } elseif ($input->has('currency')) {
            throw Refusal::input('Another `currency` needs the `target` in it.');
        }
        $after = $api->ask($id === null ? 'POST' : 'PATCH', $id === null ? 'goals' : "goals/{$id}", $fields)['data'];

        $card = Card::of($id === null ? 'new_goal' : 'change_goal', $id === null ? 'target' : 'pencil')->for($after['name'])->amount($after['target'])->links('goal', $after['id'])
            ->change('name', $before['name'] ?? null, $after['name'])
            ->change('target', $before['target'] ?? null, $after['target'], 'money')
            ->change('needed_on', $before['target_on'] ?? null, $after['target_on'], 'date')
            ->change('each_month', $before['suggested_monthly'] ?? null, $after['suggested_monthly'], 'money')
            ->change('kept_in', $before['account']['name'] ?? null, $after['account']['name'] ?? null);
        if ($before === null) {
            $card->row('visibility', 'everyone', 'choice');
        } else {
            $card->change('goal_status', $before['status'], $after['status'], 'choice');
        }

        return $card->hasRows() ? $card : throw Refusal::input('Nothing would change: it is like that already.');
    }
}
