<?php

namespace App\Modules\Forecast\Support;

use App\Modules\Forecast\Contracts\ForecastContributor;
use App\Modules\Kernel\Entitlements\ModuleGate;
use App\Modules\Kernel\Modules\ModuleRegistry;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Contracts\Container\Container;

/**
 * Who says what is coming: the modules that name a `forecast_contributor` in their manifest, and those below this module, which are registered in
 * ForecastServiceProvider.
 */
final class ForecastContributors
{
    /** @var array<string, class-string<ForecastContributor>> */
    private array $registered = [];

    public function __construct(private readonly Container $container) {}

    /**
     * @param  class-string<ForecastContributor>  $contributor
     */
    public function register(string $module, string $contributor): void
    {
        $this->registered[$module] = $contributor;
    }

    /**
     * What the acting member may know of, in no order.
     *
     * @return list<Movement>
     */
    public function movements(Window $window): array
    {
        [$gate, $context] = [$this->container->make(ModuleGate::class), $this->container->make(WorkspaceContext::class)];
        $movements = [];
        foreach ($this->all() as $module => $class) {
            if (! $gate->enabled($module)) {
                continue;
            }
            /** @var ForecastContributor $contributor */
            $contributor = $this->container->make($class);
            if ($context->can($contributor->permission())) {
                array_push($movements, ...$contributor->movements($window));
            }
        }

        return $movements;
    }

    /** @return array<string, class-string> */
    private function all(): array
    {
        $named = array_map(fn ($manifest) => $manifest->forecastContributor, $this->container->make(ModuleRegistry::class)->all());

        return [...$this->registered, ...array_filter($named, is_string(...))];
    }
}
