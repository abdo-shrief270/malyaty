<?php

namespace App\Modules\Scheduled\Http\Requests;

use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Scheduled\Support\ItemInput;
use App\Modules\Scheduled\Support\Schedule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * @phpstan-import-type ItemData from ItemInput
 * @phpstan-import-type ScheduleData from ItemInput
 */
final class PreviewScheduleRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [...SaveScheduledItemRequest::scheduleRules('', 'required'), 'kind' => ['filled', Rule::in(ScheduledItem::PLANS)], ...SaveScheduledItemRequest::planRules(),
            'purchase_id' => ['filled', 'bail', 'string', 'ulid', 'prohibits:amount,total']];
    }

    public function schedule(): Schedule
    {
        return Schedule::fromInput($this->days());
    }

    /**
     * @return ScheduleData
     */
    public function days(): array
    {
        /** @var ScheduleData $data */
        $data = $this->safe()->only(['frequency', 'interval', 'starts_on', 'ends_on', 'total_occurrences']);

        return $data;
    }

    public function purchaseId(): ?string
    {
        $id = $this->validated('purchase_id');

        return $id === null ? null : Str::lower($id);
    }

    /**
     * @return ItemData|null null when only the days are asked for
     */
    public function terms(): ?array
    {
        return $this->validated('kind') === null ? null : SaveScheduledItemRequest::withMoney($this->safe()->except(['purchase_id', ...array_keys($this->days())]));
    }
}
