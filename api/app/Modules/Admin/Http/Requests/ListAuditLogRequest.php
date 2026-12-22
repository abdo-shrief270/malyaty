<?php

namespace App\Modules\Admin\Http\Requests;

use App\Modules\Admin\Http\Requests\Concerns\ReadsListQuery;
use App\Modules\Admin\Support\AdminAudit;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ListAuditLogRequest extends FormRequest
{
    use ReadsListQuery;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'filter' => ['sometimes', 'array'],
            'filter.admin_id' => ['sometimes', 'string', 'max:26'],
            'filter.action' => ['sometimes', 'string', 'max:100'],
            'filter.subject_type' => ['sometimes', Rule::in(AdminAudit::SUBJECTS)],
            'filter.subject_id' => ['sometimes', 'string', 'max:64'],
            'filter.created_at' => ['sometimes', 'array'],
            'filter.created_at.from' => ['sometimes', 'date'],
            'filter.created_at.to' => ['sometimes', 'date'],
        ];
    }

    /**
     * @return array{admin_id: string|null, action: string|null, subject_type: string|null, subject_id: string|null, from: string|null, to: string|null}
     */
    public function filters(): array
    {
        $filter = $this->query('filter');
        $range = is_array($filter) && is_array($filter['created_at'] ?? null) ? $filter['created_at'] : [];

        return [
            'admin_id' => $this->text('admin_id'),
            'action' => $this->text('action'),
            'subject_type' => $this->text('subject_type'),
            'subject_id' => $this->text('subject_id'),
            'from' => is_string($range['from'] ?? null) && $range['from'] !== '' ? $range['from'] : null,
            'to' => is_string($range['to'] ?? null) && $range['to'] !== '' ? $range['to'] : null,
        ];
    }
}
