<?php

namespace App\Modules\Notifications\Support;

use App\Modules\Kernel\Entitlements\ModuleGate;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

/** Every kind of notification there is, filled by the other modules' providers when they boot. */
final class NotificationTypes
{
    /** @var array<string, NotificationType<*>> */
    private array $types = [];

    public function __construct(private readonly Container $app) {}

    /**
     * @param  NotificationType<*>  $types
     */
    public function register(NotificationType ...$types): void
    {
        foreach ($types as $type) {
            if (isset($this->types[$type->key])) {
                throw new InvalidArgumentException("The notification type [{$type->key}] is there twice.");
            }
            $this->types[$type->key] = $type;
        }
    }

    /**
     * @return NotificationType<*>|null
     */
    public function find(string $key): ?NotificationType
    {
        return $this->types[$key] ?? null;
    }

    /**
     * @return NotificationType<*>
     */
    public function get(string $key): NotificationType
    {
        return $this->types[$key] ?? throw new InvalidArgumentException("There is no notification type [{$key}].");
    }

    /**
     * @return list<NotificationType<*>>
     */
    public function all(): array
    {
        return array_values($this->types);
    }

    /** Whether there is such a row in the settings, for this member or for others. */
    public function hasGroup(string $group): bool
    {
        return array_any($this->types, fn (NotificationType $type): bool => $type->group === $group);
    }

    /**
     * Whether the acting member could see such a subject at all: its module is on and their role shows it.
     *
     * @param  NotificationType<*>  $type
     */
    public function isShown(NotificationType $type): bool
    {
        return ($type->module === null || $this->app->make(ModuleGate::class)->enabled($type->module)) && $this->app->make(WorkspaceContext::class)->can($type->permission);
    }

    /**
     * What the acting member can be told about now, in the order of the settings.
     *
     * @return list<NotificationType<*>>
     */
    public function told(): array
    {
        $context = $this->app->make(WorkspaceContext::class);

        return array_values(array_filter($this->shown(), fn (NotificationType $type): bool => array_all($type->alsoNeeds, $context->can(...))));
    }

    /**
     * Those whose subjects the acting member could see.
     *
     * @return list<NotificationType<*>>
     */
    public function shown(): array
    {
        $shown = array_filter($this->types, $this->isShown(...));
        usort($shown, fn (NotificationType $one, NotificationType $other): int => $one->order <=> $other->order);

        return $shown;
    }
}
