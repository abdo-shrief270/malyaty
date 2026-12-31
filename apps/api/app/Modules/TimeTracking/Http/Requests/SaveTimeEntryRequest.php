<?php

namespace App\Modules\TimeTracking\Http\Requests;

use App\Modules\Contacts\Http\Requests\SaveContactRequest;
use App\Modules\Projects\Http\Requests\SaveProjectRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

final class SaveTimeEntryRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $needed = $this->isMethod('POST') ? 'required' : 'filled';

        return [
            'project_id' => [$needed, 'bail', 'string', 'ulid'],
            'worked_on' => ['filled', ...SaveProjectRequest::DAY],
            'minutes' => [$needed, 'bail', 'integer:strict', 'between:1,1440'],
            'note' => ['sometimes', 'nullable', 'bail', 'string', 'max:500', SaveContactRequest::TEXT],
            'billable' => ['filled', 'boolean'],
        ];
    }

    /**
     * What the request sent, and nothing it left out.
     *
     * @return array{project_id?: string, worked_on?: string, minutes?: int, note?: string|null, is_billable?: bool}
     */
    public function fields(): array
    {
        $data = $this->validated();
        if (isset($data['project_id'])) {
            $data['project_id'] = Str::lower($data['project_id']);
        }
        if (isset($data['billable'])) {
            $data['is_billable'] = $this->boolean('billable');
            unset($data['billable']);
        }

        return $data;
    }
}
