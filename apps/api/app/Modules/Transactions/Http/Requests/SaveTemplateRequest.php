<?php

namespace App\Modules\Transactions\Http\Requests;

use App\Modules\Transactions\Models\TransactionTemplate;
use App\Modules\Transactions\Support\EntryInput;
use Illuminate\Foundation\Http\FormRequest;

/** For making and for changing a template. */
final class SaveTemplateRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('POST');

        return [
            ...($this->has('payload') ? EntryInput::templateRules($this->input('payload.type')) : []),
            'payload' => [$creating ? 'required' : 'filled', 'bail', 'array'],
            'name' => [$creating ? 'required' : 'filled', 'bail', 'string', 'max:100', EntryInput::LINE],
            'is_shared' => ['filled', 'boolean'],
            'is_favorite' => ['filled', 'boolean'],
            'sort' => $creating ? ['missing'] : ['filled', 'integer', 'min:0', 'max:'.TransactionTemplate::MAX_SORT],
        ];
    }

    /**
     * What the request sent, and nothing it left out.
     *
     * @return array{name?: string, is_shared?: bool, is_favorite?: bool, sort?: int, payload?: array<string, mixed>}
     */
    public function fields(): array
    {
        $data = $this->validated();
        foreach (['is_shared', 'is_favorite'] as $flag) {
            if (isset($data[$flag])) {
                $data[$flag] = $this->boolean($flag);
            }
        }
        if (isset($data['sort'])) {
            $data['sort'] = $this->integer('sort');
        }
        if (isset($data['payload'])) {
            $data['payload'] = EntryInput::templatePayload($data['payload'], $this->input('payload'));
        }

        return $data;
    }
}
