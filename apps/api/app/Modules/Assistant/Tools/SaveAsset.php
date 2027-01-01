<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;

final class SaveAsset extends WriteTool
{
    public function name(): string
    {
        return 'save_asset';
    }

    public function description(): string
    {
        return 'Prepares a car, a home or another thing with running costs, or a change of one when `cost_center_id` is passed. A new one needs type and name. Everybody in the workspace sees it. It records no money, also not what it was bought for.';
    }

    protected function module(): string
    {
        return 'cost_centers';
    }

    protected function permissions(): array
    {
        return ['cost_centers.create', 'cost_centers.update'];
    }

    protected function fields(): array
    {
        return [
            'cost_center_id' => self::text('The one to change. Leave it out for a new one.'),
            'type' => self::choice(['vehicle', 'property', 'equipment', 'general']),
            'name' => self::text('What the user calls it.'),
            'model' => self::text('Such as "Hyundai Elantra 2020". Empty to remove it.'),
            'plate' => self::text('The plate number. Empty to remove it.'),
            'is_archived' => self::flag('True to put it away, when it was sold for example, false to bring it back. Only for one that is there.'),
        ];
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        $id = $input->optionalId('cost_center_id');
        $before = $id === null ? null : $api->get("cost-centers/{$id}")['data'];
        $after = $api->ask($id === null ? 'POST' : 'PATCH', $id === null ? 'cost-centers' : "cost-centers/{$id}", $input->only('type', 'name', 'model', 'plate', ...($id === null ? [] : ['is_archived'])))['data'];

        $card = Card::of(match (true) {
            $before !== null => 'change_asset',
            $after['type'] === 'vehicle' => 'new_car',
            default => 'new_asset',
        }, $before === null ? AssetCards::icon($after) : 'pencil')->for($after['name'])->links('cost_center', $after['id'])
            ->change('name', $before['name'] ?? null, $after['name'])
            ->change('asset_type', $before['type'] ?? null, $after['type'], 'choice')
            ->change('model', $before['model'] ?? null, $after['model'])
            ->change('plate', $before['plate'] ?? null, $after['plate']);
        if ($before === null) {
            return $card->row('visibility', 'everyone', 'choice');
        }
        $word = fn (bool $is): string => $is ? 'yes' : 'no';
        $card->change('archived', $word($before['is_archived']), $word($after['is_archived']), 'choice');
        if ($after['is_archived'] && ! $before['is_archived']) {
            $card->note('asset_archived');
        }

        return $card->hasRows() ? $card : throw Refusal::input('Nothing would change: it is like that already.');
    }
}
