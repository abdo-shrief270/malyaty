<?php

namespace App\Modules\Kernel\Contracts;

use Symfony\Component\Yaml\Yaml;

/**
 * Reads the per-module OpenAPI files in /packages/contracts/openapi and merges them into one document (CLAUDE.md rule 8).
 *
 * Each module owns one `<module>.yaml` with its paths and schemas. Shared pieces (the error format, Money, the
 * workspace header, pagination) live in `kernel.yaml`; module files point at them with `#/components/...`, which
 * resolves once the files are merged. A `$ref` to another file (`../schemas/x.schema.json`) is pulled in as the
 * schema `X`.
 */
final class ContractRepository
{
    public const array METHODS = ['get', 'post', 'put', 'patch', 'delete'];

    /** @var array<string, mixed>|null */
    private ?array $merged = null;

    public function __construct(private readonly string $directory) {}

    /**
     * @return list<string>
     */
    public function files(): array
    {
        $files = glob($this->directory.'/*.yaml') ?: [];
        sort($files);

        return $files;
    }

    /**
     * The merged OpenAPI document.
     *
     * @return array<string, mixed>
     */
    public function merged(): array
    {
        if ($this->merged !== null) {
            return $this->merged;
        }

        $document = [
            'openapi' => '3.1.0',
            'info' => ['title' => config('app.name').' API', 'version' => '1.0.0'],
            'servers' => [['url' => '/api/v1']],
            'paths' => [],
            'components' => [],
        ];
        $owners = [];

        foreach ($this->files() as $file) {
            $name = basename($file);
            $part = Yaml::parseFile($file);
            if (! is_array($part) || ! str_starts_with((string) ($part['openapi'] ?? ''), '3.1')) {
                throw new ContractException("{$name}: not an OpenAPI 3.1 document.");
            }
            $pulledIn = [];
            $part = $this->inlineFileReferences($part, dirname($file), $pulledIn);
            foreach ($pulledIn as $schemaName => $schema) {
                $part['components']['schemas'][$schemaName] = $schema;
            }

            foreach ($part['paths'] ?? [] as $path => $operations) {
                foreach ($operations as $method => $operation) {
                    if (isset($document['paths'][$path][$method])) {
                        throw new ContractException("{$name}: ".strtoupper((string) $method)." {$path} is already defined in {$owners["{$method} {$path}"]}.");
                    }
                    $document['paths'][$path][$method] = $operation;
                    $owners["{$method} {$path}"] = $name;
                }
            }

            foreach ($part['components'] ?? [] as $kind => $components) {
                foreach ($components as $key => $component) {
                    if (isset($document['components'][$kind][$key]) && $document['components'][$kind][$key] !== $component) {
                        throw new ContractException("{$name}: components.{$kind}.{$key} is already defined in {$owners["{$kind}.{$key}"]}.");
                    }
                    $document['components'][$kind][$key] = $component;
                    $owners["{$kind}.{$key}"] = $name;
                }
            }
        }

        ksort($document['paths']);
        foreach ($document['components'] as &$components) {
            ksort($components);
        }

        return $this->merged = $document;
    }

    /**
     * Problems in the merged document itself: unresolved references, operations without an id or responses.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        $document = $this->merged();
        $problems = [];
        $operationIds = [];

        foreach ($document['paths'] as $path => $operations) {
            if (! str_starts_with((string) $path, '/')) {
                $problems[] = "Path [{$path}] must start with a slash.";
            }
            foreach ($operations as $method => $operation) {
                if (! in_array($method, self::METHODS, true)) {
                    continue;
                }
                $label = strtoupper($method)." {$path}";
                $id = $operation['operationId'] ?? null;
                if (! is_string($id) || $id === '') {
                    $problems[] = "{$label} has no operationId.";
                } elseif (isset($operationIds[$id])) {
                    $problems[] = "{$label} reuses the operationId [{$id}] of {$operationIds[$id]}.";
                } else {
                    $operationIds[$id] = $label;
                }
                if (! is_array($operation['responses'] ?? null) || $operation['responses'] === []) {
                    $problems[] = "{$label} has no responses.";
                }
            }
        }

        $this->collectBrokenReferences($document, $document, '#', $problems);

        return $problems;
    }

    /**
     * Every operation as "METHOD /path/{}" with parameter names blanked, for comparing with the routes.
     *
     * @return list<string>
     */
    public function operations(): array
    {
        $operations = [];
        foreach ($this->merged()['paths'] as $path => $methods) {
            foreach (array_keys($methods) as $method) {
                if (in_array($method, self::METHODS, true)) {
                    $operations[] = strtoupper($method).' '.self::normalise((string) $path);
                }
            }
        }
        sort($operations);

        return $operations;
    }

    /**
     * The operation for a request, or null when the contract does not have it.
     *
     * @return array<string, mixed>|null
     */
    public function operation(string $method, string $path): ?array
    {
        $wanted = self::normalise($path);
        foreach ($this->merged()['paths'] as $candidate => $methods) {
            if (self::normalise((string) $candidate) === $wanted && isset($methods[strtolower($method)])) {
                return $methods[strtolower($method)];
            }
        }

        return null;
    }

    /**
     * Follows a `#/...` reference inside the merged document.
     *
     * @return array<string, mixed>|null
     */
    public function resolve(string $reference): ?array
    {
        if (! str_starts_with($reference, '#/')) {
            return null;
        }
        $node = $this->merged();
        foreach (explode('/', substr($reference, 2)) as $segment) {
            $segment = str_replace(['~1', '~0'], ['/', '~'], $segment);
            if (! is_array($node) || ! array_key_exists($segment, $node)) {
                return null;
            }
            $node = $node[$segment];
        }

        return is_array($node) ? $node : null;
    }

    public static function normalise(string $path): string
    {
        return '/'.trim((string) preg_replace('/\{[^}]+\}/', '{}', $path), '/');
    }

    /**
     * @param  array<mixed>  $node
     * @param  array<string, mixed>  $pulledIn  schemas read from other files, by name
     * @return array<mixed>
     */
    private function inlineFileReferences(array $node, string $directory, array &$pulledIn): array
    {
        foreach ($node as $key => $value) {
            if ($key === '$ref' && is_string($value) && ! str_starts_with($value, '#')) {
                $file = realpath($directory.'/'.$value);
                $base = realpath($this->directory.'/..');
                if ($file === false || $base === false || ! str_starts_with($file, $base)) {
                    throw new ContractException("Cannot read the referenced file [{$value}].");
                }
                $schema = json_decode((string) file_get_contents($file), true, 64, JSON_THROW_ON_ERROR);
                $name = str_replace(' ', '', ucwords(str_replace(['-', '_', '.'], ' ', basename($file, '.schema.json'))));
                unset($schema['$schema'], $schema['$id']);
                $pulledIn[$name] = $schema;
                $node[$key] = "#/components/schemas/{$name}";
            } elseif (is_array($value)) {
                $node[$key] = $this->inlineFileReferences($value, $directory, $pulledIn);
            }
        }

        return $node;
    }

    /**
     * @param  array<mixed>  $node
     * @param  array<string, mixed>  $document
     * @param  list<string>  $problems
     */
    private function collectBrokenReferences(array $node, array $document, string $at, array &$problems): void
    {
        foreach ($node as $key => $value) {
            if ($key === '$ref' && is_string($value)) {
                if ($this->resolve($value) === null) {
                    $problems[] = "{$at} points at [{$value}], which does not exist.";
                }
            } elseif (is_array($value)) {
                $this->collectBrokenReferences($value, $document, "{$at}/{$key}", $problems);
            }
        }
    }
}
