<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;

final class ChangeSettings extends WriteTool
{
    public function name(): string
    {
        return 'change_settings';
    }

    public function description(): string
    {
        return 'Prepares a change of the workspace: its name, whether it is for personal or freelance use, its country, time zone or language. The base currency can never change.';
    }

    protected function permissions(): array
    {
        return ['tenancy.manage'];
    }

    protected function fields(): array
    {
        return [
            'name' => self::text('The new name.'),
            'persona' => self::choice(['essentials', 'freelancer'], '"essentials" for personal use, "freelancer" for somebody with clients. Not for a company.'),
            'country' => self::text('ISO 3166 code of two letters.'),
            'timezone' => self::text('Such as "Africa/Cairo".'),
            'locale' => self::choice(['ar', 'en']),
        ];
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        $path = 'workspaces/'.$api->get('me/capabilities')['workspace']['id'];
        // A change of nothing answers with what is there. To look at it takes another right, which not everybody has who may change it.
        $before = $api->ask('PATCH', $path)['data'];
        $after = $api->ask('PATCH', $path, $input->only('name', 'persona', 'country', 'timezone', 'locale'))['data'];
        $card = Card::of('settings', 'settings')->for($after['name'])
            ->change('name', $before['name'], $after['name'])
            ->change('persona', $before['persona'], $after['persona'], 'choice')
            ->change('country', $before['country'], $after['country'])
            ->change('timezone', $before['timezone'], $after['timezone'])
            ->change('locale', $before['locale'], $after['locale'], 'choice');

        return $card->hasRows() ? $card : throw Refusal::input('Nothing would change: it is like that already.');
    }
}
