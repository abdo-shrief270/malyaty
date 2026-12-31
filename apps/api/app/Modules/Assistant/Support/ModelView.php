<?php

namespace App\Modules\Assistant\Support;

use App\Modules\Ai\Support\SpokenMoney;
use App\Modules\Kernel\Money\Money;

/**
 * An answer of the API as Claude reads it: amounts as "1500.50 EGP", and nothing that costs words and says nothing to it.
 */
final class ModelView
{
    private const array LEFT_OUT = [
        'can', 'created_at', 'updated_at', 'sort', 'icon', 'color', 'owner_user_id', 'created_by', 'fx_typed', 'fx_rate', 'attachments', 'source',
        'in_use_by', 'branch_id', 'project_id', 'department_id', 'cost_center_id', 'origin', 'system_key', 'opening_on', 'holder', 'linked_user_id', 'direction_sign',
    ];

    public function __construct(private readonly SpokenMoney $money) {}

    public function of(mixed $data): mixed
    {
        if (! is_array($data)) {
            return $data;
        }
        if (count($data) === 2 && is_int($data['amount'] ?? null) && is_string($data['currency'] ?? null)) {
            return $this->money->write(Money::fromArray($data)).' '.$data['currency'];
        }

        $view = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array($key, self::LEFT_OUT, true)) {
                continue;
            }
            $value = $this->of($value);
            if ($value !== null && $value !== []) {
                $view[$key] = $value;
            }
        }

        return $view;
    }

    public function json(mixed $data): string
    {
        return (string) json_encode($this->of($data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
