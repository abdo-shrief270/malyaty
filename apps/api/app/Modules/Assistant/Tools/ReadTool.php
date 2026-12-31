<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;

/** Finds something. It runs at once. */
abstract class ReadTool extends Tool
{
    /**
     * @return array<string, mixed> what the API answered
     *
     * @throws Refusal
     */
    abstract public function read(ToolInput $input, InnerApi $api): array;
}
