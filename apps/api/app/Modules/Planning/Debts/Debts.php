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
 * It is asked only while that module is on (`$whenOff` is for what the modules below still know of these debts when it is not) and the acting member holds the permission. The closure reads through `visibleTo($userId)`, and leaves out what
 * another one has, or it would be owed twice.
 */
final class Debts
{
    /** @var array<string, array{on: array{string, Closure(string): list<Debt>}, off: array{string, Closure(string): list<Debt>}|null}> */
    private array $sources = [];

    public function __construct(private readonly Container $container) {}

    /**
     * @param  Closure(string): list<Debt>  $owed
     * @param  array{string, Closure(string): list<Debt>}|null  $whenOff  the permission and what is known of these debts while the module is off
     */
    public function register(string $module, string $permission, Closure $owed, ?array $whenOff = null): void
    {
        $this->sources[$module] = ['on' => [$permission, $owed], 'off' => $whenOff];
    }

    /** @return list<Debt> what the acting member sees */
    public function seen(): array
    {
        $context = $this->container->make(WorkspaceContext::class);
        $debts = [];
        foreach ($this->asked() as [$permission, $owed]) {
            array_push($debts, ...$context->can($permission) ? $owed((string) $context->userId()) : []);
        }

        return $debts;
    }

    /** @return list<string> what the acting member may not see, such as `dues` */
    public function leavesOut(): array
    {
        $context = $this->container->make(WorkspaceContext::class);

        return array_values(array_map(
            fn (array $source): string => strstr($source['on'][0], '.', true) ?: $source['on'][0],
            array_intersect_key($this->sources, array_filter($this->asked(), fn (array $source): bool => ! $context->can($source[0]))),
        ));
    }

    /** @return array<string, array{string, Closure(string): list<Debt>}> */
    private function asked(): array
    {
        $modules = $this->container->make(ModuleGate::class);

        return array_filter(array_combine(array_keys($this->sources), array_map(fn (string $module, array $source): ?array => $source[$modules->enabled($module) ? 'on' : 'off'], array_keys($this->sources), $this->sources)));
    }
}
