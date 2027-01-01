<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;
use App\Modules\Entitlements\Support\WorkspaceEntitlements;
use App\Modules\Kernel\Tenancy\WorkspaceContext;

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

    public function fieldsOfModules(): array
    {
        return ['card_payment' => 'forecast', 'goals_count' => 'forecast'];
    }

    public function isOffered(WorkspaceContext $context, WorkspaceEntitlements $entitlements): bool
    {
        return parent::isOffered($context, $entitlements) || ($entitlements->enabled('forecast') && $context->can('forecast.manage'));
    }

    protected function fields(): array
    {
        return [
            'name' => self::text('The new name.'),
            'persona' => self::choice(['essentials', 'freelancer'], '"essentials" for personal use, "freelancer" for somebody with clients. Not for a company.'),
            'country' => self::text('ISO 3166 code of two letters.'),
            'timezone' => self::text('Such as "Africa/Cairo".'),
            'locale' => self::choice(['ar', 'en']),
            'card_payment' => self::choice(['full', 'minimum'], 'For `look_ahead`: whether all that is due on credit cards is taken off what can be spent, or only the least. This and `goals_count` go on a card of their own.'),
            'goals_count' => self::flag('For `look_ahead`: whether what goals need is taken off what can be spent.'),
        ];
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        if ($input->has('card_payment') || $input->has('goals_count')) {
            return self::whatCounts($input, $api);
        }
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

    /** Never together with the others: who changes the workspace holds it, and who changes this holds the settings first and needs the workspace next. */
    private static function whatCounts(ToolInput $input, InnerApi $api): Card
    {
        if ($input->only('name', 'persona', 'country', 'timezone', 'locale') !== []) {
            throw Refusal::input('`card_payment` and `goals_count` go on a card of their own. Call this once for them and once for the rest.');
        }
        $before = $api->get('forecast/settings')['data'];
        $after = $api->ask('PUT', 'forecast/settings', ['card_payment' => $input->text('card_payment') ?? $before['card_payment'], 'with_goals' => $input->flag('goals_count') ?? $before['with_goals']])['data'];
        if ([$before['card_payment'], $before['with_goals']] === [$after['card_payment'], $after['with_goals']]) {
            throw Refusal::input('Nothing would change: it is like that already.');
        }

        // The API takes both as a whole. So the one that stays is on the card too: it is saved like that, also when somebody changes it meanwhile.
        $row = fn (Card $card, string $label, string $was, string $value): Card => $card->row($label, $value, 'choice', $was === $value ? null : $was);

        return $row($row(Card::of('what_counts', 'trending-up')->note('counts_for_all'), 'card_payment', $before['card_payment'], $after['card_payment']),
            'goals_count', $before['with_goals'] ? 'yes' : 'no', $after['with_goals'] ? 'yes' : 'no');
    }
}
