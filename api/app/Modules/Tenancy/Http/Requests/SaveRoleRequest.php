<?php

namespace App\Modules\Tenancy\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class SaveRoleRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('POST');

        return [
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:100'],
            'permissions' => [$creating ? 'present' : 'sometimes', 'array', 'max:500'],
            'permissions.*' => ['string', 'max:100'],
        ];
    }

    /**
     * @return list<string>|null
     */
    public function permissionKeys(): ?array
    {
        if (! $this->has('permissions')) {
            return null;
        }

        return array_values(array_filter((array) $this->input('permissions'), 'is_string'));
    }
}
