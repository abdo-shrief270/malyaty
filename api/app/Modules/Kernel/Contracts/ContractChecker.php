<?php

namespace App\Modules\Kernel\Contracts;

use Illuminate\Routing\Router;

/**
 * Compares the contract with the routes the application really has, both ways.
 */
final class ContractChecker
{
    public function __construct(private readonly ContractRepository $contracts, private readonly Router $router) {}

    /**
     * @return list<string> every disagreement, empty when the contract and the implementation match
     */
    public function problems(): array
    {
        $problems = $this->contracts->problems();

        $contract = $this->contracts->operations();
        $routes = $this->routes();

        foreach (array_diff($routes, $contract) as $route) {
            $problems[] = "{$route} is a route without a contract entry.";
        }
        foreach (array_diff($contract, $routes) as $operation) {
            $problems[] = "{$operation} is in the contract but has no route.";
        }

        return $problems;
    }

    /**
     * Every API route as "METHOD /path/{}", relative to /api/v1.
     *
     * @return list<string>
     */
    public function routes(): array
    {
        $routes = [];
        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            $uri = '/'.trim($route->uri(), '/');
            if (! str_starts_with($uri, '/api/v1/') || $route->isFallback) {
                continue;
            }
            foreach ($route->methods() as $method) {
                if (in_array(strtolower($method), ContractRepository::METHODS, true)) {
                    $routes[] = $method.' '.ContractRepository::normalise(substr($uri, strlen('/api/v1')));
                }
            }
        }
        sort($routes);

        return array_values(array_unique($routes));
    }
}
