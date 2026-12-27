<?php

namespace App\Modules\Dashboard\Support;

use Illuminate\Contracts\Container\Container;
use LogicException;

/**
 * How the data of each widget is made. A module that lists a widget in its manifest registers its source in the `boot()` of
 * its service provider:
 *
 *     $this->app->make(WidgetSources::class)->register('safe_to_spend', SafeToSpendWidget::class);
 *
 * A widget nobody registered comes without data, and the clients load it themselves.
 */
final class WidgetSources
{
    /** @var array<string, class-string<WidgetSource>> */
    private array $sources = [];

    public function __construct(private readonly Container $container) {}

    /**
     * @param  string  $key  the `key` of the widget in the manifest
     * @param  class-string<WidgetSource>  $source  made by the container for each request
     */
    public function register(string $key, string $source): void
    {
        if (isset($this->sources[$key]) && $this->sources[$key] !== $source) {
            throw new LogicException("The widget [{$key}] already has its data from {$this->sources[$key]}.");
        }
        $this->sources[$key] = $source;
    }

    public function find(string $key): ?WidgetSource
    {
        return isset($this->sources[$key]) ? $this->container->make($this->sources[$key]) : null;
    }
}
