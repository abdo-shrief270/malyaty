<?php

namespace App\Modules\Admin\Http\Resources;

use App\Modules\Admin\Models\AdminAuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AdminAuditLog
 */
final class AdminAuditEntryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $key = 'admin::audit.actions.'.$this->action;
        $summary = __($key);

        return [
            'id' => $this->id,
            'admin' => $this->admin === null ? null : UserRef::of($this->admin),
            'action' => $this->action,
            // An action without a sentence yet still reads as its key.
            'summary' => is_string($summary) && $summary !== $key ? $summary : $this->action,
            'subject' => $this->subject_type === null || $this->subject_id === null ? null : [
                'type' => $this->subject_type,
                'id' => $this->subject_id,
                'label' => $this->subject_label,
            ],
            'changes' => (object) $this->changes,
            'ip' => $this->ip,
            'user_agent' => $this->user_agent,
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
