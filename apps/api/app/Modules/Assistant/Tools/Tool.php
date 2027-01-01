<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Entitlements\Support\WorkspaceEntitlements;
use App\Modules\Kernel\Tenancy\WorkspaceContext;

/** Something Claude can ask for. Its texts are for Claude, in English. */
abstract class Tool
{
    abstract public function name(): string;

    abstract public function description(): string;

    /** @return list<string> the member needs one of these to be offered it. What they may do is still for the API to say */
    abstract protected function permissions(): array;

    /** @return array<string, array<string, mixed>> JSON schema of each field */
    abstract protected function fields(): array;

    /** @return list<string> */
    protected function required(): array
    {
        return [];
    }

    /** The feature it belongs to, when that can be off or paused. */
    protected function module(): ?string
    {
        return null;
    }

    /** @return array<string, string> fields that are only there with a feature that is on and not paused, and which it is: the member has to see what is in it too */
    public function fieldsOfModules(): array
    {
        return [];
    }

    public function isOffered(WorkspaceContext $context, WorkspaceEntitlements $entitlements): bool
    {
        $module = $this->module();

        return ($module === null || ($entitlements->enabled($module) && $entitlements->pausedMessage($module) === null)) && array_filter($this->permissions(), $context->can(...)) !== [];
    }

    /** @return array{name: string, description: string, inputSchema: array<string, mixed>} */
    public function definition(): array
    {
        return ['name' => $this->name(), 'description' => $this->description(), 'inputSchema' => [
            'type' => 'object',
            'properties' => $this->fields(),
            'required' => $this->required(),
        ]];
    }

    /** @return array<string, mixed> */
    protected static function text(string $description): array
    {
        return ['type' => 'string', 'description' => $description];
    }

    /**
     * @param  list<string>  $values
     * @return array<string, mixed>
     */
    protected static function choice(array $values, string $description = ''): array
    {
        return ['type' => 'string', 'enum' => $values, ...($description === '' ? [] : ['description' => $description])];
    }

    /** @return array<string, mixed> */
    protected static function flag(string $description): array
    {
        return ['type' => 'boolean', 'description' => $description];
    }

    /** @return array<string, mixed> */
    protected static function amount(string $description): array
    {
        return self::text($description.' A plain number with a dot for decimals, such as "1500.50".');
    }

    /** @return array<string, mixed> */
    protected static function day(string $description): array
    {
        return self::text($description.' As YYYY-MM-DD.');
    }
}
