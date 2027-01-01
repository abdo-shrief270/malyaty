<?php

namespace App\Modules\Branches\Support;

use App\Modules\Branches\Models\Branch;
use App\Modules\Kernel\Entitlements\ModuleGate;
use App\Modules\Kernel\Http\Errors\ApiException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * The branches a client chose for a row. Call it inside the transaction that writes the row: until that ends the branch cannot
 * be deleted, because Actions\DeleteBranch needs the row `for update`, which `for key share` keeps waiting. An archived one takes
 * nothing new; do not ask about one the row has already. While the module is off there is none.
 */
final class EntryBranches
{
    public function __construct(private readonly ModuleGate $modules) {}

    /**
     * All of them in one query. All fields that are wrong are named in one answer.
     *
     * @param  array<string, string>  $ids  ids by the field they came in, such as `branch_id`
     */
    public function many(array $ids): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Branches are held for a row only inside the transaction that writes it.');
        }

        $ids = array_map(Str::lower(...), $ids);
        $found = ! $this->modules->enabled('branches') ? collect() : Branch::query()
            ->whereKey(array_values(array_unique(array_filter($ids, Str::isUlid(...)))))->orderBy('id')->lock('for key share')->get()->keyBy('id');

        $problems = [];
        foreach ($ids as $field => $id) {
            if ($found->get($id)?->is_archived !== false) {
                // The same for "not there" and "not yours".
                $problems[$field] = [__('branches::errors.'.($found->has($id) ? 'branch_is_archived' : 'branch_unknown'))];
            }
        }
        if ($problems !== []) {
            throw ApiException::unprocessable('validation_failed', details: ['fields' => $problems]);
        }
    }
}
