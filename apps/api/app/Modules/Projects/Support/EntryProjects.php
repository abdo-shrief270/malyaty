<?php

namespace App\Modules\Projects\Support;

use App\Modules\Kernel\Entitlements\ModuleGate;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Projects\Models\Project;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * The projects a client chose for a row of this or another module. Call it inside the transaction that writes the row:
 *
 *     $project = $this->projects->one($data['project_id']);
 *
 * Until that transaction ends the project cannot be deleted: Actions\DeleteProject needs the row `for update`, which
 * `for key share` keeps waiting. Its other fields can change, also its client and currency: what is made of those is billing,
 * and holds the project with ProjectBilling. A project of any status is fine. While the module is off there is none.
 */
final class EntryProjects
{
    public function __construct(private readonly ModuleGate $modules) {}

    public function one(string $id, string $field = 'project_id'): Project
    {
        return $this->many([$field => $id])[$field];
    }

    /**
     * Several at once, in one query. All fields that are wrong are named in one answer.
     *
     * @param  array<string, string>  $ids  project ids by the field they came in, such as `lines.0.project_id`
     * @return array<string, Project> by the same fields
     */
    public function many(array $ids): array
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Projects are held for a row only inside the transaction that writes it.');
        }

        $ids = array_map(Str::lower(...), $ids);
        $found = ! $this->modules->enabled('projects') ? collect() : Project::query()
            ->whereKey(array_values(array_unique(array_filter($ids, Str::isUlid(...)))))->lock('for key share')->get()->keyBy('id');

        $projects = array_filter(array_map(fn (string $id) => $found->get($id), $ids));
        // The same for "not there" and "not yours".
        $unknown = array_diff_key($ids, $projects);

        return $unknown === [] ? $projects : throw ApiException::unprocessable('validation_failed', details: [
            'fields' => array_map(fn (): array => [__('projects::errors.project_unknown')], $unknown),
        ]);
    }
}
