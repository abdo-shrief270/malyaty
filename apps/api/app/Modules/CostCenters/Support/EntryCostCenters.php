<?php

namespace App\Modules\CostCenters\Support;

use App\Modules\CostCenters\Models\CostCenter;
use App\Modules\Kernel\Entitlements\ModuleGate;
use App\Modules\Kernel\Http\Errors\ApiException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * The cost centers a client chose for a row of this or another module. Call it inside the transaction that writes the row:
 *
 *     $costCenter = $this->costCenters->one($data['cost_center_id']);
 *
 * Until that transaction ends the cost center cannot be deleted: Actions\DeleteCostCenter needs the row `for update`, which
 * `for key share` keeps waiting. An archived one takes nothing new; do not ask about one the row has already. While the module
 * is off there is none.
 */
final class EntryCostCenters
{
    public function __construct(private readonly ModuleGate $modules) {}

    public function one(string $id, string $field = 'cost_center_id'): CostCenter
    {
        return $this->many([$field => $id])[$field];
    }

    /**
     * Several at once, in one query. All fields that are wrong are named in one answer.
     *
     * @param  array<string, string>  $ids  ids by the field they came in, such as `lines.0.cost_center_id`
     * @return array<string, CostCenter> by the same fields
     */
    public function many(array $ids): array
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Cost centers are held for a row only inside the transaction that writes it.');
        }

        $ids = array_map(Str::lower(...), $ids);
        $found = ! $this->modules->enabled('cost_centers') ? collect() : CostCenter::query()
            ->whereKey(array_values(array_unique(array_filter($ids, Str::isUlid(...)))))->lock('for key share')->get()->keyBy('id');

        $costCenters = $problems = [];
        foreach ($ids as $field => $id) {
            $costCenter = $found->get($id);
            if ($costCenter === null || $costCenter->is_archived) {
                // The same for "not there" and "not yours".
                $problems[$field] = [__('cost_centers::errors.'.($costCenter === null ? 'cost_center_unknown' : 'cost_center_is_archived'))];
            } else {
                $costCenters[$field] = $costCenter;
            }
        }

        return $problems === [] ? $costCenters : throw ApiException::unprocessable('validation_failed', details: ['fields' => $problems]);
    }
}
