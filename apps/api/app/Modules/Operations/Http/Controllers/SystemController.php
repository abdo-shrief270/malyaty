<?php

namespace App\Modules\Operations\Http\Controllers;

use App\Modules\Operations\Support\SystemReport;
use Illuminate\Http\JsonResponse;

final class SystemController
{
    public function show(SystemReport $report): JsonResponse
    {
        return new JsonResponse(['data' => $report->now()]);
    }
}
