<?php

namespace App\Modules\Assistant\Support;

use App\Modules\Ai\Support\SpokenMoney;
use App\Modules\Kernel\Money\Money;

/** What Claude passed to a tool. It is as trustworthy as anything a client sends: the API checks the rest. */
final readonly class ToolInput
{
    /** @param  array<string, mixed>  $values */
    public function __construct(public array $values) {}

    public function has(string $key): bool
    {
        return isset($this->values[$key]) && $this->values[$key] !== '';
    }

    public function text(string $key): ?string
    {
        $value = $this->values[$key] ?? null;

        return is_scalar($value) && ! is_bool($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
    }

    public function flag(string $key): ?bool
    {
        return is_bool($this->values[$key] ?? null) ? $this->values[$key] : null;
    }

    /** An id, safe to put in a path. */
    public function id(string $key): string
    {
        return $this->optionalId($key) ?? throw Refusal::input("`{$key}` is missing. Take it from the context or from a tool that finds it.");
    }

    public function optionalId(string $key): ?string
    {
        $id = $this->text($key);
        if ($id !== null && preg_match('/\A[0-9a-hjkmnp-tv-z]{26}\z/i', $id) !== 1) {
            throw Refusal::input("`{$key}` is not an id. Take it from the context or from a tool that finds it.");
        }

        return $id === null ? null : strtolower($id);
    }

    public function money(string $key, string $currency): Money
    {
        return app(SpokenMoney::class)->parse($this->values[$key] ?? null, $currency)
            ?? throw Refusal::input("`{$key}` must be a plain number such as \"1500.50\", with no more decimals than {$currency} has.");
    }

    /**
     * The fields of these that were passed, under the names the API has for them.
     *
     * @return array<string, mixed>
     */
    public function only(string ...$keys): array
    {
        // An empty text empties the field. Null is how a model leaves a field out.
        return array_map(fn (mixed $value) => $value === '' ? null : $value, array_filter(
            array_intersect_key($this->values, array_flip($keys)),
            fn (mixed $value) => $value !== null,
        ));
    }
}
