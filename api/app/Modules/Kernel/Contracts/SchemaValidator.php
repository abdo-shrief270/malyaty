<?php

namespace App\Modules\Kernel\Contracts;

use stdClass;

/**
 * Checks a decoded JSON value against a schema from the contract. It covers the part of JSON Schema the contracts
 * use: type, enum, const, properties, required, additionalProperties, items, allOf, anyOf, oneOf, `$ref`, minimum,
 * maximum, minLength, maxLength, pattern and the formats date, date-time and email.
 * Decode the JSON with objects (not associative arrays), so `{}` and `[]` stay different.
 */
final class SchemaValidator
{
    public function __construct(private readonly ContractRepository $contracts) {}

    /**
     * @param  array<string, mixed>  $schema
     * @return list<string> what is wrong, empty when the value fits
     */
    public function validate(mixed $value, array $schema, string $at = '$'): array
    {
        if (isset($schema['$ref'])) {
            $target = $this->contracts->resolve((string) $schema['$ref']);

            return $target === null ? ["{$at}: unknown reference {$schema['$ref']}"] : $this->validate($value, $target, $at);
        }

        $errors = [];

        foreach ($schema['allOf'] ?? [] as $part) {
            $errors = [...$errors, ...$this->validate($value, $part, $at)];
        }
        foreach (['anyOf', 'oneOf'] as $keyword) {
            if (isset($schema[$keyword])) {
                $matches = count(array_filter($schema[$keyword], fn (array $option) => $this->validate($value, $option, $at) === []));
                if ($matches === 0 || ($keyword === 'oneOf' && $matches > 1)) {
                    $errors[] = "{$at}: matches {$matches} of the {$keyword} options";
                }
            }
        }

        if (isset($schema['type'])) {
            $types = (array) $schema['type'];
            if (array_filter($types, fn (string $type) => $this->is($value, $type)) === []) {
                return [...$errors, "{$at}: expected ".implode('|', $types).', got '.$this->typeOf($value)];
            }
        }
        if (array_key_exists('const', $schema) && $value !== $schema['const']) {
            $errors[] = "{$at}: expected the constant ".json_encode($schema['const']);
        }
        if (isset($schema['enum']) && ! in_array($value, $schema['enum'], true)) {
            $errors[] = "{$at}: ".json_encode($value).' is not one of '.json_encode($schema['enum']);
        }

        if (is_string($value)) {
            $errors = [...$errors, ...$this->validateString($value, $schema, $at)];
        }
        if ((is_int($value) || is_float($value))) {
            if (isset($schema['minimum']) && $value < $schema['minimum']) {
                $errors[] = "{$at}: {$value} is below the minimum {$schema['minimum']}";
            }
            if (isset($schema['maximum']) && $value > $schema['maximum']) {
                $errors[] = "{$at}: {$value} is above the maximum {$schema['maximum']}";
            }
        }

        if ($value instanceof stdClass) {
            $properties = $schema['properties'] ?? [];
            foreach ($schema['required'] ?? [] as $required) {
                if (! property_exists($value, $required)) {
                    $errors[] = "{$at}: missing `{$required}`";
                }
            }
            foreach (get_object_vars($value) as $name => $item) {
                if (isset($properties[$name])) {
                    $errors = [...$errors, ...$this->validate($item, $properties[$name], "{$at}.{$name}")];
                } elseif (($schema['additionalProperties'] ?? true) === false) {
                    $errors[] = "{$at}: `{$name}` is not in the contract";
                } elseif (is_array($schema['additionalProperties'] ?? null)) {
                    $errors = [...$errors, ...$this->validate($item, $schema['additionalProperties'], "{$at}.{$name}")];
                }
            }
        }

        if (is_array($value) && isset($schema['items'])) {
            foreach (array_values($value) as $index => $item) {
                $errors = [...$errors, ...$this->validate($item, $schema['items'], "{$at}[{$index}]")];
            }
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return list<string>
     */
    private function validateString(string $value, array $schema, string $at): array
    {
        $errors = [];
        $length = mb_strlen($value);
        if (isset($schema['minLength']) && $length < $schema['minLength']) {
            $errors[] = "{$at}: shorter than {$schema['minLength']}";
        }
        if (isset($schema['maxLength']) && $length > $schema['maxLength']) {
            $errors[] = "{$at}: longer than {$schema['maxLength']}";
        }
        if (isset($schema['pattern']) && preg_match('~'.str_replace('~', '\\~', (string) $schema['pattern']).'~u', $value) !== 1) {
            $errors[] = "{$at}: does not match the pattern {$schema['pattern']}";
        }

        // Formats this validator knows. Any other format is documentation only.
        $valid = match ($schema['format'] ?? null) {
            'date' => preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $part) === 1 && checkdate((int) $part[2], (int) $part[3], (int) $part[1]),
            'date-time' => preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/', $value) === 1 && strtotime($value) !== false,
            'email' => filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
            default => true,
        };
        if (! $valid) {
            $errors[] = "{$at}: ".json_encode($value)." is not a {$schema['format']}";
        }

        return $errors;
    }

    private function is(mixed $value, string $type): bool
    {
        return match ($type) {
            'object' => $value instanceof stdClass,
            'array' => is_array($value),
            'string' => is_string($value),
            'integer' => is_int($value),
            'number' => is_int($value) || is_float($value),
            'boolean' => is_bool($value),
            'null' => $value === null,
            default => false,
        };
    }

    private function typeOf(mixed $value): string
    {
        return match (true) {
            $value instanceof stdClass => 'object',
            is_array($value) => 'array',
            default => strtolower(gettype($value)),
        };
    }
}
