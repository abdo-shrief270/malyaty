<?php

namespace App\Modules\TimeTracking\Http\Resources;

use App\Modules\Projects\Support\BillableWork;
use App\Modules\TimeTracking\Models\TimeEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;
use LogicException;

/**
 * Make one with one(), and prepare a list with load(): both read the invoices of all entries at once.
 *
 * @mixin TimeEntry
 */
final class TimeEntryResource extends JsonResource
{
    public static function one(TimeEntry $entry): self
    {
        return new self(tap(TimeEntry::query(), self::load(...))->findOrFail($entry->id));
    }

    /**
     * @param  Builder<TimeEntry>  $entries
     */
    public static function load(Builder $entries): void
    {
        $entries->with(['project', 'user'])->afterQuery(function (Collection $page): void {
            /** @var Collection<int, TimeEntry> $page */
            $invoices = app(BillableWork::class)->invoicesOfTime(array_map(strval(...), array_values($page->modelKeys())));
            foreach ($page as $entry) {
                $entry->on = ['is_invoiced' => array_key_exists($entry->id, $invoices), 'invoice' => $invoices[$entry->id] ?? null];
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $on = $this->resource->on ?? throw new LogicException('Load time entries with TimeEntryResource::load().');

        return [
            'id' => $this->id,
            'project' => ['id' => $this->project->id, 'name' => $this->project->name],
            'user' => ['id' => $this->user->id, 'name' => $this->user->name],
            'worked_on' => $this->worked_on,
            'minutes' => $this->minutes,
            'note' => $this->note,
            'billable' => $this->is_billable,
            ...$on,
            'can' => [
                'update' => ! $on['is_invoiced'] && Gate::allows('update', $this->resource),
                'delete' => ! $on['is_invoiced'] && Gate::allows('delete', $this->resource),
            ],
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
