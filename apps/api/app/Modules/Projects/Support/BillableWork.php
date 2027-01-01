<?php

namespace App\Modules\Projects\Support;

use App\Modules\Kernel\Entitlements\ModuleGate;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Where time tracking and invoicing meet, without knowing each other. Each registers what it can tell when its provider boots:
 *
 *     $this->app->make(BillableWork::class)->useTime(TimeOfProjects::class);
 *
 * and asks here for what the other one knows. It is right also while the other module is switched off: work on an invoice stays
 * on it, but there is no time to put on one, and nobody sees either. While it is paused for everybody nobody sees them, and what
 * is recorded goes on.
 *
 * @phpstan-import-type WorkInvoice from InvoiceSource
 */
final class BillableWork
{
    /** @var class-string<TimeSource>|null */
    private ?string $time = null;

    /** @var class-string<InvoiceSource>|null */
    private ?string $invoices = null;

    // The gate and the context are looked up when they are needed: this object outlives the request they belong to.
    public function __construct(private readonly Container $container) {}

    /**
     * @param  class-string<TimeSource>  $source
     */
    public function useTime(string $source): void
    {
        $this->time = $source;
    }

    /**
     * @param  class-string<InvoiceSource>  $source
     */
    public function useInvoices(string $source): void
    {
        $this->invoices = $source;
    }

    /**
     * The minutes worked on projects, as far as the acting member may know them.
     *
     * @param  list<string>  $projectIds
     * @return array<string, array{worked: int, billable: int}>|null for each project; null when the module is off or their role
     *                                                               does not let them see time
     */
    public function minutes(array $projectIds): ?array
    {
        if ($this->time === null || ! $this->sees('time_tracking')) {
            return null;
        }
        $minutes = $projectIds === [] ? [] : $this->container->make($this->time)->minutes($projectIds);

        return array_replace(array_fill_keys($projectIds, ['worked' => 0, 'billable' => 0]), $minutes);
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, array{project_id: string, minutes: int, is_billable: bool}> see TimeSource::hold()
     */
    public function holdTime(array $ids): array
    {
        return $this->time === null || $ids === [] || ! $this->isOn('time_tracking') ? [] : $this->container->make($this->time)->hold($ids);
    }

    /**
     * The invoices some work is on. What the acting member may not see comes as null: that there is one is no secret.
     *
     * @param  list<string>  $ids
     * @return array<string, WorkInvoice|null> by milestone, only those on an invoice
     */
    public function invoicesOfMilestones(array $ids): array
    {
        return $this->invoices === null || $ids === [] ? [] : $this->forMember($this->container->make($this->invoices)->ofMilestones($ids));
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, WorkInvoice|null> the same by time entry
     */
    public function invoicesOfTime(array $ids): array
    {
        return $this->invoices === null || $ids === [] ? [] : $this->forMember($this->container->make($this->invoices)->ofTime($ids));
    }

    /**
     * Narrows a query down to the time that is on an invoice, or that is on none.
     *
     * @param  Builder<covariant Model>  $query
     */
    public function whereInvoiced(Builder $query, string $column, bool $invoiced = true): void
    {
        if ($this->invoices !== null) {
            $query->whereIn($column, $this->container->make($this->invoices)->timeEntryIds(), not: ! $invoiced);
        } elseif ($invoiced) {
            $query->whereRaw('false');
        }
    }

    /**
     * @param  array<string, WorkInvoice>  $invoices
     * @return array<string, WorkInvoice|null>
     */
    private function forMember(array $invoices): array
    {
        return $this->sees('invoicing') ? $invoices : array_map(fn () => null, $invoices);
    }

    private function sees(string $module): bool
    {
        return $this->isOn($module) && $this->container->make(ModuleGate::class)->pausedMessage($module) === null
            && $this->container->make(WorkspaceContext::class)->can($module.'.view');
    }

    private function isOn(string $module): bool
    {
        return $this->container->make(ModuleGate::class)->enabled($module);
    }
}
