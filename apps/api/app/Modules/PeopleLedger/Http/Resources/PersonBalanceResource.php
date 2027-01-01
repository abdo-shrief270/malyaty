<?php

namespace App\Modules\PeopleLedger\Http\Resources;

use App\Modules\Contacts\Models\Contact;
use App\Modules\PeopleLedger\Support\PeopleBalances;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * `PersonBalance` in the contract, of a contact that PeopleBalances read.
 *
 * @mixin Contact
 */
final class PersonBalanceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return ['contact' => ['id' => $this->id, 'name' => $this->name], ...PeopleBalances::of($this->resource)];
    }
}
