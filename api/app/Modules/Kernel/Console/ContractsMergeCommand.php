<?php

namespace App\Modules\Kernel\Console;

use App\Modules\Kernel\Contracts\ContractRepository;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;

final class ContractsMergeCommand extends Command
{
    protected $signature = 'contracts:merge {--output= : Where to write the merged document (default: storage/app/contracts/openapi.json)}';

    protected $description = 'Merge the per-module OpenAPI files in /contracts into one document';

    public function handle(ContractRepository $contracts, Filesystem $files): int
    {
        $output = $this->option('output') ?: storage_path('app/contracts/openapi.json');

        $files->ensureDirectoryExists(dirname($output));
        $files->put($output, json_encode($contracts->merged(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");

        $this->components->info('Merged '.count($contracts->files())." files into {$output}.");

        return self::SUCCESS;
    }
}
