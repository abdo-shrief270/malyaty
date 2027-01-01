<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;

final class SaveCategory extends WriteTool
{
    public function name(): string
    {
        return 'save_category';
    }

    public function description(): string
    {
        return 'Prepares a new category, or a change of one when `category_id` is passed.';
    }

    protected function permissions(): array
    {
        return ['categories.create', 'categories.update'];
    }

    protected function fields(): array
    {
        return [
            'category_id' => self::text('The one to change. Leave it out for a new one.'),
            'name' => self::text('Its name.'),
            'kind' => self::choice(['expense', 'income'], 'Needed for a new one without a parent.'),
            'parent_id' => self::text('The category it goes under. Empty to take it out.'),
            'budget_group' => self::choice(['needs', 'wants', 'savings'], 'Which part of the income its spending belongs to, for who plans by these. Only for an expense category.'),
            'is_archived' => self::flag('True to put it away, false to bring it back. Only for one that is there.'),
        ];
    }

    public function fieldsOfModules(): array
    {
        return ['budget_group' => 'budgets'];
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        $id = $input->optionalId('category_id');
        $before = $id === null ? null : $api->get("categories/{$id}")['data'];
        $after = $api->ask($id === null ? 'POST' : 'PATCH', $id === null ? 'categories' : "categories/{$id}", $input->only('name', 'kind', 'parent_id', 'budget_group', ...($id === null ? [] : ['is_archived'])))['data'];
        $parent = fn (?array $category): ?string => ($category['parent_id'] ?? null) === null ? null : $api->get('categories/'.$category['parent_id'])['data']['name'];

        $card = Card::of($id === null ? 'new_category' : 'change_category', $id === null ? 'plus' : 'pencil')->for($after['name'])->links('category', $after['id']);
        if ($before === null) {
            return $card->row('name', $after['name'])->row('kind', $after['kind'], 'choice')->row('under', $parent($after))
                ->row('budget_group', $input->has('budget_group') ? $after['budget_group'] : null, 'choice');
        }
        $card->change('name', $before['name'], $after['name'])
            ->change('kind', $before['kind'], $after['kind'], 'choice')
            ->change('under', $parent($before), $parent($after))
            ->change('budget_group', $before['budget_group'], $after['budget_group'], 'choice')
            ->change('archived', $before['is_archived'] ? 'yes' : 'no', $after['is_archived'] ? 'yes' : 'no', 'choice');

        return $card->hasRows() ? $card : throw Refusal::input('Nothing would change: it is like that already.');
    }
}
