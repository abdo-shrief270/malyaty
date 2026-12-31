<?php

namespace App\Modules\Assistant;

use App\Modules\Assistant\Models\ProposedAction;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

final class AssistantServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Relation::morphMap(['assistant_action' => ProposedAction::class]);

        RateLimiter::for('assistant', fn (Request $request): Limit => Limit::perMinute(20)->by('assistant:'.$request->user()?->getAuthIdentifier()));
    }
}
