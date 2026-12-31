<?php

namespace App\Modules\Projects\Actions;

use App\Modules\Contacts\Support\EntryContacts;
use App\Modules\Currency\Support\Currencies;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Support\ProjectUsage;
use App\Modules\Projects\Support\Refused;
use Illuminate\Support\Facades\DB;

/** Creates a project or changes one. Its client and currency are fixed once something of it is billed. */
final class SaveProject
{
    /** The amounts of a project, by the field they come in. */
    private const array AMOUNTS = ['contract_amount' => 'contract', 'hourly_rate' => 'hourly_rate', 'budget' => 'budget'];

    public function __construct(
        private readonly EntryContacts $contacts,
        private readonly ProjectUsage $usage,
        private readonly Currencies $currencies,
        private readonly WorkspaceContext $context,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @param  Project|null  $project  null for a new one, which needs `contact_id`, `name` and `billing_type`
     * @param  array{contact_id?: string, name?: string, status?: string, billing_type?: string, currency?: string, contract_amount?: Money|null, hourly_rate?: Money|null, budget?: Money|null, starts_on?: string|null, ends_on?: string|null, notes?: string|null}  $data  only what changes
     */
    public function handle(?Project $project, array $data): Project
    {
        return DB::transaction(function () use ($project, $data): Project {
            // Whoever bills something for the project holds it `for share`, which this waits for and keeps out.
            $project = $project === null
                ? new Project(['currency' => $this->context->requireWorkspace()->baseCurrency(), 'created_by' => $this->context->userId()])
                : Project::query()->lock('for no key update')->findOrFail($project->id);

            $contactId = $data['contact_id'] ?? $project->contact_id ?? '';
            $currency = $data['currency'] ?? $project->currency;
            $isOther = $contactId !== $project->contact_id || $currency !== $project->currency;
            if ($project->exists && $isOther && $this->usage->isBilled($project)) {
                throw Refused::conflict('project_is_billed');
            }
            if ($contactId !== $project->contact_id) {
                $project->contact_id = $this->contacts->one($contactId)->id;
            }
            if ($currency !== $project->currency) {
                $this->changeCurrency($project, $currency);
            }
            $project->fill(array_diff_key($data, self::AMOUNTS, ['contact_id' => 1, 'currency' => 1]));
            $this->setAmounts($project, $data);
            if ($project->starts_on !== null && $project->ends_on !== null && $project->ends_on < $project->starts_on) {
                throw Refused::field('ends_on', 'ends_before_start');
            }

            $this->write($project);

            return $project;
        });
    }

    /**
     * Its figures stay: 500 pounds become 500 dollars. Nothing is billed, so all its milestones are planned.
     */
    private function changeCurrency(Project $project, string $currency): void
    {
        $from = $project->currency;
        $project->currency = $currency;
        if (! $project->exists) {
            return;
        }

        $units = [$this->currencies->minorUnit($from), $this->currencies->minorUnit($currency)];
        foreach (self::AMOUNTS as $field => $attribute) {
            $amount = $project->getAttribute($attribute);
            if ($amount !== null) {
                $project->setAttribute($attribute, self::within($field, $amount->convert($currency, '1', ...$units)));
            }
        }
        foreach ($project->milestones()->lockForUpdate()->get() as $milestone) {
            $milestone->update(['amount' => self::within('currency', $milestone->amount->convert($currency, '1', ...$units))]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function setAmounts(Project $project, array $data): void
    {
        foreach (self::AMOUNTS as $field => $attribute) {
            if (array_key_exists($field, $data)) {
                $amount = $data[$field];
                if ($amount !== null && $amount->currency !== $project->currency) {
                    throw Refused::field($field, 'other_currency');
                }
                $project->setAttribute($attribute, $amount);
            }
        }
        if ($project->billing_type === Project::HOURLY) {
            if (isset($data['contract_amount'])) {
                throw Refused::field('contract_amount', 'hourly_has_no_price');
            }
            // One that was for a fixed price before.
            $project->contract = null;
            if ($project->hourly_rate === null) {
                throw Refused::field('hourly_rate', 'rate_needed');
            }
        }
    }

    private function write(Project $project): void
    {
        $isNew = ! $project->exists;
        $changes = ActivityLogger::changes($project);
        if (! $isNew && $project->isDirty('notes')) {
            $changes['also_changed'] = ['notes'];
        }
        if (! $isNew && ! $project->isDirty()) {
            return;
        }
        $project->save();
        $this->activity->record($isNew ? 'project.created' : 'project.updated', $project, $isNew
            ? $project->only(['name', 'contact_id', 'status', 'billing_type', 'currency', 'contract_amount', 'hourly_rate_amount', 'budget_amount'])
            : $changes);
    }

    /** A currency with fewer decimals can leave nothing of a small amount, and one with more too much of a large one. */
    private static function within(string $field, Money $amount): Money
    {
        return $amount->isPositive() && $amount->amount <= Project::MAX_AMOUNT ? $amount : throw Refused::field($field, 'amount_out_of_range');
    }
}
