<?php

namespace App\Modules\Transactions\Actions;

use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Transactions\Models\TransactionTemplate;
use Illuminate\Support\Facades\DB;

/** Deletes a template for good. What was recorded with it stays. */
final class DeleteTemplate
{
    public function __construct(private readonly WorkspaceContext $context, private readonly ActivityLogger $activity) {}

    public function handle(TransactionTemplate $template): void
    {
        DB::transaction(function () use ($template): void {
            $template = TransactionTemplate::query()->visibleTo((string) $this->context->userId())->lockForUpdate()->findOrFail($template->id);
            $this->activity->record('transaction_template.deleted', $template, ['name' => $template->name]);
            $template->delete();
        });
    }
}
