<?php

namespace App\Modules\Calendar\Http\Requests;

use App\Modules\Calendar\Models\CalendarFeed;
use App\Modules\Contacts\Http\Requests\SaveContactRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class SaveFeedRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => [$this->isMethod('POST') ? 'required' : 'filled', 'bail', 'string', 'max:100', SaveContactRequest::LINE],
            'include' => ['filled', 'bail', 'list', 'max:'.count(CalendarFeed::INCLUDE)],
            'include.*' => ['bail', 'string', Rule::in(CalendarFeed::INCLUDE), 'distinct'],
            'shows_amounts' => ['filled', 'boolean:strict'],
        ];
    }

    /**
     * What the request sent, and nothing it left out.
     *
     * @return array{name?: string, include?: list<string>, shows_amounts?: bool}
     */
    public function fields(): array
    {
        $data = $this->validated();
        if (isset($data['include'])) {
            $data['include'] = array_values(array_intersect(CalendarFeed::INCLUDE, $data['include']));
        }

        return $data;
    }
}
