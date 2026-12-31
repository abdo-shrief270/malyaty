<?php

namespace App\Modules\Assistant\Actions;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;
use App\Modules\Assistant\Tools\WriteTool;
use App\Modules\Attachments\Support\FileStore;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Support\Facades\DB;

/** Tries what Claude asks for and takes it back, whatever comes of it. What is left is the card that says what it would do. */
final class PrepareAction
{
    public function __construct(private readonly WorkspaceContext $context, private readonly FileStore $files) {}

    /**
     * @param  array<string, mixed>  $input  as WriteTool::settle() left it
     *
     * @throws Refusal
     */
    public function handle(WriteTool $tool, array $input, InnerApi $api): Card
    {
        return $this->files->withoutWriting(function () use ($tool, $input, $api): Card {
            DB::beginTransaction();
            try {
                return self::perform($tool, $input, $api, $this->context);
            } finally {
                DB::rollBack();
            }
        });
    }

    /** @param  array<string, mixed>  $input */
    public static function perform(WriteTool $tool, array $input, InnerApi $api, WorkspaceContext $context): Card
    {
        if ($tool->switchesModules()) {
            Workspace::query()->lockForUpdate()->findOrFail($context->requireId());
        }

        return $tool->perform(new ToolInput($input), $api);
    }
}
