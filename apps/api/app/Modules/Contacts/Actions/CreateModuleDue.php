<?php

namespace App\Modules\Contacts\Actions;

use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Support\DueBook;
use App\Modules\Contacts\Support\EntryContacts;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * For the module that makes dues of a kind (docs/01-architecture.md §6): an invoice was sent, a milestone was reached.
 *
 *     DB::transaction(function () use ($milestone) {
 *         $milestone = Milestone::query()->lockForUpdate()->findOrFail($milestone->id);
 *         $due = $this->createDue->handle(Due::MILESTONE, $milestone, contactId: $project->contact_id,
 *             direction: Due::RECEIVABLE, title: $milestone->title, amount: $milestone->amount, dueOn: $milestone->due_on);
 *         $milestone->update(['due_id' => $due->id]);
 *     });
 *
 * Hold your own record while you call it: nothing here stops a record from making its due twice, because some records
 * make several.
 *
 * With an origin only your module changes the due (ChangeModuleDue, CancelModuleDue, ReopenModuleDue). Only a loan and a
 * vendor's bill may go without one, because a bill has no table of its own (docs/02-data-model.md §L): members then
 * change it at the dues endpoints like one of kind `other`, and DeleteDue deletes it.
 *
 * It checks no permission: the acting member needs those of your module.
 */
final class CreateModuleDue
{
    public function __construct(private readonly EntryContacts $contacts, private readonly DueBook $dues, private readonly WorkspaceContext $context) {}

    /**
     * @param  Model|null  $origin  a tenant model of the calling module, with an alias in the morph map
     * @param  string  $contactId  answers `422 validation_failed` on `contact_id` when it is not in this workspace; an
     *                             archived contact is fine, because the record is there already
     * @param  string  $title  shown in lists; longer than Due::MAX_TITLE it is cut
     * @param  bool  $withoutActor  the activity log does not say who made it: the money moved in a private account, and the
     *                              due is everybody's
     */
    public function handle(
        string $kind,
        ?Model $origin,
        string $contactId,
        string $direction,
        string $title,
        Money $amount,
        ?string $dueOn = null,
        ?string $projectId = null,
        ?string $notes = null,
        bool $withoutActor = false,
    ): Due {
        if ($kind === Due::OTHER || ! in_array($direction, Due::KINDS[$kind] ?? [], true)) {
            throw new InvalidArgumentException("No module makes a due of kind [{$kind}] that is [{$direction}].");
        }
        if ($origin === null && ! in_array($kind, [Due::LOAN, Due::VENDOR_BILL], true)) {
            throw new InvalidArgumentException("A due of kind [{$kind}] needs the record that made it.");
        }
        if ($origin !== null && ($origin->getMorphClass() === $origin::class || $origin->getAttribute('workspace_id') !== $this->context->id())) {
            throw new InvalidArgumentException($origin::class.' cannot make a due: it needs an alias in the morph map and has to be in the bound workspace.');
        }

        return DB::transaction(fn (): Due => $this->dues->add(new Due([
            'contact_id' => $this->contacts->one($contactId, current: strtolower($contactId))->id,
            'direction' => $direction,
            'kind' => $kind,
            'title' => mb_substr($title, 0, Due::MAX_TITLE),
            'amount' => $amount,
            'due_on' => $dueOn,
            'origin_type' => $origin?->getMorphClass(),
            'origin_id' => $origin?->getKey(),
            'project_id' => $projectId,
            'notes' => $notes,
            'created_by' => $this->context->userId(),
        ]), $withoutActor));
    }
}
