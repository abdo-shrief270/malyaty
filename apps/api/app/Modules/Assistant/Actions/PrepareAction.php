<?php

namespace App\Modules\Assistant\Actions;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;
use App\Modules\Assistant\Tools\WriteTool;
use App\Modules\Attachments\Support\FileStore;
use Illuminate\Support\Facades\DB;

/** Tries what Claude asks for and takes it back, whatever comes of it. What is left is the card that says what it would do. */
final class PrepareAction
{
    public function __construct(private readonly FileStore $files) {}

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
                return $tool->perform(new ToolInput($input), $api);
            } finally {
                DB::rollBack();
            }
        });
    }
}
