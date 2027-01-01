<?php

namespace App\Modules\Attachments\Support;

use App\Modules\Attachments\Models\Attachment;
use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Entitlements\ModuleGate;
use App\Modules\Kernel\Http\Errors\ApiException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use InvalidArgumentException;

/**
 * The records that can carry files. A module adds its own when its provider boots:
 *
 *     $this->app->make(AttachableTypes::class)->register('transaction', Transaction::class, 'transactions');
 *
 * The alias is what the API and the database say. It also enters Laravel's morph map, so it is the name of the model
 * wherever a morph type is stored, the activity log included.
 *
 * This class also answers the one question about access to a record: may this user see it. See README.md.
 */
final class AttachableTypes
{
    /** @var array<string, array{model: class-string<Model>, module: string}> */
    private array $types = [];

    public function __construct(private readonly Container $app) {}

    /**
     * @param  class-string<Model>  $model  a tenant model with a policy that answers `view` and `update`
     * @param  string  $module  the key of the module that owns the model; while it is off, its records are out of reach
     */
    public function register(string $alias, string $model, string $module): void
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,49}$/', $alias) !== 1) {
            throw new InvalidArgumentException("The attachable type [{$alias}] is not a snake_case name.");
        }
        if (! in_array(BelongsToWorkspace::class, class_uses_recursive($model), true)) {
            throw new InvalidArgumentException("[{$model}] cannot carry attachments: it is not a tenant model.");
        }
        $known = $this->types[$alias]['model'] ?? Relation::getMorphedModel($alias) ?? $model;
        if ($known !== $model) {
            throw new InvalidArgumentException("The attachable type [{$alias}] already stands for [{$known}].");
        }

        $this->types[$alias] = ['model' => $model, 'module' => $module];
        Relation::morphMap([$alias => $model]);
    }

    /**
     * @return list<string>
     */
    public function aliases(): array
    {
        return array_keys($this->types);
    }

    /**
     * The types of modules the bound workspace has on.
     *
     * @return list<string>
     */
    public function enabledAliases(): array
    {
        $modules = $this->app->make(ModuleGate::class);

        return array_keys(array_filter($this->types, fn (array $type) => $modules->enabled($type['module'])));
    }

    public function has(string $alias): bool
    {
        return isset($this->types[$alias]);
    }

    public function aliasOf(Model $record): string
    {
        foreach ($this->types as $alias => $type) {
            if ($record instanceof $type['model']) {
                return $alias;
            }
        }

        throw new InvalidArgumentException('['.$record::class.'] is not registered in AttachableTypes.');
    }

    /**
     * The record if it is in the bound workspace and the user may see it. Null otherwise, whatever the reason: a
     * caller that answers all of them alike tells nobody what exists.
     */
    public function visible(string $alias, string $id, Authenticatable $user): ?Model
    {
        if (! in_array($alias, $this->enabledAliases(), true) || preg_match('/^[0-9a-z]{26}$/', $id) !== 1) {
            return null;
        }

        $query = $this->types[$alias]['model']::query();
        if ($query->hasNamedScope('visibleTo')) {
            $query->scopes(['visibleTo' => [$user]]);
        }
        $record = $query->find($id);

        return $record !== null && $this->app->make(Gate::class)->forUser($user)->allows('view', $record) ? $record : null;
    }

    /**
     * While a super-admin has the record's module stopped its files are held up like its own routes. Only for what a person
     * asks for here, after it is clear that they may see the record: a job, such as the copy of somebody's data, goes on.
     *
     * @throws ApiException `503 module_paused`
     */
    public function ensureNotPaused(string $alias): void
    {
        $module = $this->types[$alias]['module'];
        $paused = $this->app->make(ModuleGate::class)->pausedMessage($module);
        if ($paused !== null) {
            throw ApiException::modulePaused($module, $paused);
        }
    }

    /** The attachment's record under the same rule. What it finds becomes the attachment's `attachable` relation. */
    public function visibleRecordOf(Attachment $attachment, Authenticatable $user): ?Model
    {
        $record = $this->visible($attachment->attachable_type, $attachment->attachable_id, $user);
        if ($record !== null) {
            $attachment->setRelation('attachable', $record);
        }

        return $record;
    }
}
