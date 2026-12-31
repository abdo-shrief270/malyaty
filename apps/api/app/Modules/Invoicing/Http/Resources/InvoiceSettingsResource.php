<?php

namespace App\Modules\Invoicing\Http\Resources;

use App\Modules\Attachments\Http\Resources\AttachmentResource;
use App\Modules\Invoicing\Models\InvoiceSettings;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * @mixin InvoiceSettings
 */
final class InvoiceSettingsResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...$this->resource->only(['business_name', 'tagline', 'address', 'payment_details', 'default_notes', 'default_language', 'due_days', 'prefix', 'next_number', 'digits']),
            'next_number_text' => $this->numberText(),
            'logo' => $this->logo !== null && app(WorkspaceContext::class)->can('attachments.view') ? new AttachmentResource($this->logo) : null,
            'can' => ['update' => Gate::allows('manage', InvoiceSettings::class)],
        ];
    }
}
