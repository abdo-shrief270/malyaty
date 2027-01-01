<?php

namespace App\Modules\Analytics\Http\Controllers;

use App\Modules\Analytics\Http\Requests\ShowGrowthRequest;
use App\Modules\Analytics\Support\Growth;
use Illuminate\Http\JsonResponse;

final class GrowthController
{
    public function show(ShowGrowthRequest $request, Growth $growth): JsonResponse
    {
        return new JsonResponse(['data' => $growth->of($request->days(), $request->accountType())]);
    }
}
