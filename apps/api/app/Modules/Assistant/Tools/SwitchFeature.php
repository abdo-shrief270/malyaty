<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;

final class SwitchFeature extends WriteTool
{
    public function name(): string
    {
        return 'switch_feature';
    }

    public function description(): string
    {
        return 'Prepares switching a feature of the app on or off for everybody in the workspace. Nothing is deleted. See `list_features` for the keys.';
    }

    protected function permissions(): array
    {
        return ['entitlements.manage'];
    }

    protected function fields(): array
    {
        return ['key' => self::text('The key of the feature.'), 'enabled' => self::flag('True for on.')];
    }

    protected function required(): array
    {
        return ['key', 'enabled'];
    }

    public function switchesModules(): bool
    {
        return true;
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        $key = (string) $input->text('key');
        if (preg_match('/\A[a-z0-9_]{1,60}\z/', $key) !== 1) {
            throw Refusal::input('`key` is not a key of `list_features`.');
        }
        $enabled = $input->flag('enabled') ?? throw Refusal::input('`enabled` is true or false.');
        $changed = $api->ask('PATCH', "modules/{$key}", ['enabled' => $enabled])['meta']['changed'];
        if ($changed === []) {
            throw Refusal::input('Nothing would change: it is like that already.');
        }

        $card = Card::of($enabled ? 'feature_on' : 'feature_off', 'layout-grid');
        foreach ($changed as $one) {
            $card->row('feature', $one, 'feature');
        }

        return $card;
    }
}
