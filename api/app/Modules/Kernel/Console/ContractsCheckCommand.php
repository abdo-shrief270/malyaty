<?php

namespace App\Modules\Kernel\Console;

use App\Modules\Kernel\Contracts\ContractChecker;
use App\Modules\Kernel\Contracts\ContractException;
use Illuminate\Console\Command;

final class ContractsCheckCommand extends Command
{
    protected $signature = 'contracts:check';

    protected $description = 'Validate the OpenAPI files in /contracts and compare them with the API routes';

    public function handle(ContractChecker $checker): int
    {
        try {
            $problems = $checker->problems();
        } catch (ContractException $e) {
            $problems = [$e->getMessage()];
        }

        foreach ($problems as $problem) {
            $this->components->error($problem);
        }
        if ($problems === []) {
            $this->components->info('The contract and the routes match.');
        }

        return $problems === [] ? self::SUCCESS : self::FAILURE;
    }
}
