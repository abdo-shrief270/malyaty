<?php

namespace App\Modules\Planning\Actions;

use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Planning\Models\Scenario;
use App\Modules\Planning\Support\Refused;
use App\Modules\Planning\Support\SeenItems;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Keeps or changes a scenario of the acting member.
 *
 * @phpstan-import-type Adjustment from Scenario
 */
final class SaveScenario
{
    public function __construct(private readonly WorkspaceContext $context, private readonly SeenItems $items, private readonly ActivityLogger $activity) {}

    /**
     * @param  Scenario|null  $scenario  null for a new one, which needs both fields
     * @param  array{name?: string, adjustments?: list<Adjustment>}  $data
     */
    public function handle(?Scenario $scenario, array $data): Scenario
    {
        $userId = $this->context->userId() ?? throw new LogicException('A scenario needs an acting member.');

        return DB::transaction(function () use ($scenario, $data, $userId): Scenario {
            if ($scenario === null) {
                $this->holdPlace($userId);
                $scenario = new Scenario(['user_id' => $userId, 'adjustments' => []]);
            } else {
                $scenario = Scenario::query()->visibleTo($userId)->lockForUpdate()->findOrFail($scenario->id);
            }
            $this->refuseUnseen($data['adjustments'] ?? [], $scenario->itemIds());

            $scenario->fill($data);
            if (! $scenario->exists) {
                $scenario->save();
                $this->activity->record('forecast_scenario.created', $scenario, ['name' => $scenario->name]);
            } elseif ($scenario->isDirty()) {
                $changes = ActivityLogger::changes($scenario);
                unset($changes['adjustments']);
                $this->activity->record('forecast_scenario.updated', $scenario, [...$changes, ...$scenario->isDirty('adjustments') ? ['also_changed' => ['adjustments']] : []]);
                $scenario->save();
            }

            return $scenario;
        });
    }

    /** One after the other, so that two at once do not both take the last place. */
    private function holdPlace(string $userId): void
    {
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ["scenarios:{$this->context->requireId()}:{$userId}"]);
        if (Scenario::query()->visibleTo($userId)->count() >= Scenario::MAX) {
            throw Refused::conflict('scenario_limit_reached');
        }
    }

    /**
     * An item the member does not see is refused like one that does not exist. One that the scenario had already may be gone by now.
     *
     * @param  list<Adjustment>  $adjustments
     * @param  list<string>  $had
     */
    private function refuseUnseen(array $adjustments, array $had): void
    {
        $ids = array_column($adjustments, 'item_id');
        $known = [...array_keys($this->items->titles(array_values(array_diff($ids, $had)))), ...$had];
        foreach ($adjustments as $index => $one) {
            if (isset($one['item_id']) && ! in_array($one['item_id'], $known, true)) {
                throw Refused::field("adjustments.{$index}.item_id", 'item_unknown');
            }
        }
    }
}
