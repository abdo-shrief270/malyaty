<?php

namespace App\Modules\Analytics\Http\Controllers;

use App\Modules\Analytics\Actions\RecordScreens;
use App\Modules\Analytics\Http\Requests\StoreEventsRequest;
use App\Modules\Auth\Models\User;
use Illuminate\Http\Response;

final class EventController
{
    public function store(StoreEventsRequest $request, RecordScreens $record): Response
    {
        /** @var User $user */
        $user = $request->user();
        $record->handle($user->id, $request->uses());

        return response()->noContent(202);
    }
}
