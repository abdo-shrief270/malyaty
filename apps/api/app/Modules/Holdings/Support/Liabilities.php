<?php

namespace App\Modules\Holdings\Support;

use App\Modules\Kernel\Entitlements\ModuleGate;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Closure;
use Illuminate\Contracts\Container\Container;

/**
 * What is owed besides cards, accounts below zero and dues, from the modules that know it. Loans and instalments of Scheduled are registered here,
 * in HoldingsServiceProvider. A module above this one does it in its own service provider:
 *
 *     $this->app->make(Liabilities::class)->register('leases', 'leases.view',
 *         fn (string $userId, array $days): array => [new Liability($plan->id, $plan->title, [$day => $left], $next, 9)]);
 *
 * It is asked only while that module is on and the acting member holds the permission. The closure reads through `visibleTo($userId)`, and
 * leaves out what is a due already, or it would be owed twice.
 */
final class Liabilities
{
    /** @var array<string, array{string, Closure(string, list<string>): list<Liability>}> */
    private array $sources = [];

    public function __construct(private readonly Container $container) {}

    /**
     * @param  Closure(string, list<string>): list<Liability>  $owed  the acting member and the days (Y-m-d), the earliest first
     */
    public function register(string $module, string $permission, Closure $owed): void
    {
        $this->sources[$module] = [$permission, $owed];
    }

    /**
     * @param  list<string>  $days
     * @return array<string, list<Liability>> by module
     */
    public function on(array $days): array
    {
        $userId = (string) $this->container->make(WorkspaceContext::class)->userId();

        return array_map(fn (array $source): array => $source[1]($userId, $days), $this->seen());
    }

    /** @return list<string> the modules whose part the acting member sees */
    public function parts(): array
    {
        return array_keys($this->seen());
    }

    /** @return array<string, array{string, Closure(string, list<string>): list<Liability>}> */
    private function seen(): array
    {
        $context = $this->container->make(WorkspaceContext::class);
        $modules = $this->container->make(ModuleGate::class);

        return array_filter($this->sources, fn (array $source, string $module): bool => $context->can($source[0]) && $modules->enabled($module), ARRAY_FILTER_USE_BOTH);
    }
}
