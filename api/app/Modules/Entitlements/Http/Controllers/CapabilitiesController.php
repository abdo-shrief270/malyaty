<?php

namespace App\Modules\Entitlements\Http\Controllers;

use App\Modules\Entitlements\Support\CapabilitiesBuilder;
use Illuminate\Http\JsonResponse;

final class CapabilitiesController
{
    /** Open to every active member, whatever their role: without it a client cannot draw anything. */
    public function show(CapabilitiesBuilder $capabilities): JsonResponse
    {
        return new JsonResponse($capabilities->build());
    }
}
