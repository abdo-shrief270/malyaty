<?php

namespace App\Modules\Reports\Support;

use App\Modules\Accounts\Models\Account;
use App\Modules\Categories\Models\Tag;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Kernel\Entitlements\ModuleGate;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use InvalidArgumentException;

/**
 * What a report can be grouped by. A module adds its own in its service provider, and the web offers it without a change there:
 *
 *     $this->app->make(ReportGroups::class)->register(new ReportGroup(
 *         'project', 'projects::reports.group', 'projects::reports.none', 'transaction_lines.project_id',
 *         fn (array $ids): array => Project::query()->whereKey($ids)->pluck('name', 'id')->all(),
 *         ['projects.view', 'transactions.view'], 'projects'));
 */
final class ReportGroups
{
    public const string CATEGORY = 'category';

    public const string MONTH = 'month';

    /** @var array<string, ReportGroup> */
    private array $groups = [];

    /** @param  Container  $app  this lives longer than a request, and the workspace and its modules do not */
    public function __construct(private readonly Container $app)
    {
        $group = fn (string $key, mixed ...$more): ReportGroup => new ReportGroup($key, "reports::custom.groups.{$key}", "reports::custom.none.{$key}", ...$more);
        foreach ([
            $group(self::CATEGORY),
            $group(self::MONTH),
            $group('contact', column: 'transactions.contact_id', permissions: ['contacts.view'],
                names: fn (array $ids): array => Contact::query()->whereKey($ids)->pluck('name', 'id')->all()),
            $group('account', column: 'transactions.account_id', permissions: ['accounts.view'],
                names: fn (array $ids): array => Account::query()->visibleTo((string) $this->context()->userId())->whereKey($ids)->pluck('name', 'id')->all()),
            $group('tag', column: 'taggables.tag_id', permissions: ['categories.view'],
                names: fn (array $ids): array => Tag::query()->whereKey($ids)->pluck('name', 'id')->all(),
                join: fn (Builder $lines) => $lines->leftJoin('taggables', fn (JoinClause $tags) => $tags->on('taggables.taggable_id', '=', 'transactions.id')
                    ->on('taggables.workspace_id', '=', 'transactions.workspace_id')
                    ->where('taggables.taggable_type', (new Transaction)->getMorphClass()))),
        ] as $one) {
            $this->register($one);
        }
    }

    public function register(ReportGroup $group): void
    {
        if (isset($this->groups[$group->key])) {
            throw new InvalidArgumentException("Reports can be grouped by [{$group->key}] already.");
        }
        $this->groups[$group->key] = $group;
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys($this->groups);
    }

    /** @return list<ReportGroup> what the acting member can choose in this workspace */
    public function offered(): array
    {
        return array_values(array_filter($this->groups, fn (ReportGroup $group): bool => $this->isOn($group) && $this->isAllowed($group)));
    }

    /** @throws ApiException `403` for a group whose module is off, or that the acting member may not see */
    public function get(string $key): ReportGroup
    {
        $group = $this->groups[$key] ?? throw new InvalidArgumentException("No report is grouped by [{$key}].");
        if (! $this->isOn($group)) {
            throw ApiException::forbidden('module_disabled', details: ['module' => $group->module]);
        }

        return $this->isAllowed($group) ? $group : throw ApiException::forbidden();
    }

    private function isOn(ReportGroup $group): bool
    {
        return $group->module === null || $this->app->make(ModuleGate::class)->enabled($group->module);
    }

    private function isAllowed(ReportGroup $group): bool
    {
        return array_all($group->permissions, fn (string $permission): bool => $this->context()->can($permission));
    }

    private function context(): WorkspaceContext
    {
        return $this->app->make(WorkspaceContext::class);
    }
}
