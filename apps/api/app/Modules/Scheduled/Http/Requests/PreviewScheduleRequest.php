<?php

namespace App\Modules\Scheduled\Http\Requests;

use App\Modules\Scheduled\Support\Schedule;
use Illuminate\Foundation\Http\FormRequest;

final class PreviewScheduleRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return SaveScheduledItemRequest::scheduleRules('', 'required');
    }

    public function schedule(): Schedule
    {
        /** @var array{frequency: string, starts_on: string} $data */
        $data = $this->validated();

        return Schedule::fromInput($data);
    }
}
