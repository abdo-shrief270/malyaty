<?php

namespace App\Modules\Planning\Debts;

use App\Modules\Kernel\Entitlements\ModuleGate;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Closure;
use Illuminate\Contracts\Container\Container;

/**
 * Who says what is owed. Cards, loans, instalments and dues are registered in PlanningServiceProvider, because their modules are below this one or work without
 * it. A module above this one does it in its own service provider:
 *
 *     $this->app->make(Debts::class)->register('leases', 'leases.view', fn (string $userId): array => [new Debt(...)]);
 *
 * It is asked only while that module is on and the acting member holds the permission. The closure reads through `visibleTo($userId)`, and leaves out what
 * another one has, or it would be owed twice.
 */
final class Debts
{
    /** @var array<string, array{string, Closure(string): list<Debt>}> */
    private array $sources = [];

    public function __construct(private readonly Container $container) {}

    /**
     * @param  Closure(string): list<Debt>  $owed
     */
    public function register(string $module, string $permission, Closure $owed): void
    {
        $this->sources[$module] = [$permission, $owed];
    }

    /** @return list<Debt> what the acting member sees */
    public function seen(): array
    {
        $context = $this->container->make(WorkspaceContext::class);
        $debts = [];
        foreach ($this->on() as [$permission, $owed]) {
            array_push($debts, ...$context->can($permission) ? $owed((string) $context->userId()) : []);
        }

        return $debts;
    }

    /** @return list<string> what the acting member may not see, such as `dues` */
    public function leavesOut(): array
    {
        $context = $this->container->make(WorkspaceContext::class);

        return array_values(array_map(
            fn (array $source): string => strstr($source[0], '.', true) ?: $source[0],
            array_filter($this->on(), fn (array $source): bool => ! $context->can($source[0])),
        ));
    }

    /** @return array<string, array{string, Closure(string): list<Debt>}> */
    private function on(): array
    {
        return array_filter($this->sources, $this->container->make(ModuleGate::class)->enabled(...), ARRAY_FILTER_USE_KEY);
    }
}
