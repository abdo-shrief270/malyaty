<?php

namespace App\Modules\Contacts\Http\Resources;

use App\Modules\Contacts\Models\Contact;
use App\Modules\Contacts\Models\Due;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * @mixin Contact
 */
final class ContactResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'phone' => $this->phone,
            'email' => $this->email,
            'notes' => $this->notes,
            'is_client' => $this->is_client,
            'is_vendor' => $this->is_vendor,
            'is_employee' => $this->is_employee,
            'is_person' => $this->is_person,
            'linked_user_id' => $this->linked_user_id,
            'is_archived' => $this->is_archived,
            'balance' => Gate::allows('viewAny', Due::class) ? $this->openBalance() : null,
            'can' => [
                'update' => Gate::allows('update', $this->resource),
                'delete' => Gate::allows('delete', $this->resource),
            ],
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
