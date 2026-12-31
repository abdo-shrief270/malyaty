<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\ToolInput;

final class ListFeatures extends ReadTool
{
    public function name(): string
    {
        return 'list_features';
    }

    public function description(): string
    {
        return 'The features of the app with their keys and whether each is on.';
    }

    protected function permissions(): array
    {
        return ['entitlements.view'];
    }

    protected function fields(): array
    {
        return [];
    }

    public function definition(): array
    {
        // An empty list would be sent as [] and not as {}.
        return ['name' => $this->name(), 'description' => $this->description(), 'inputSchema' => ['type' => 'object']];
    }

    public function read(ToolInput $input, InnerApi $api): array
    {
        return array_map(fn (array $feature) => ['key' => $feature['key'], 'enabled' => $feature['enabled'], 'always_on' => $feature['core'], 'state' => $feature['state']], $api->get('modules')['data']);
    }
}
