<?php

namespace App\Modules\Planning;

use App\Modules\Planning\Debts\Debts;
use App\Modules\Planning\Debts\Sources;
use App\Modules\Planning\Models\Scenario;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

final class PlanningServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Debts::class);
    }

    public function boot(): void
    {
        // The `subject_type` in the activity log.
        Relation::morphMap(['forecast_scenario' => Scenario::class]);

        $debts = $this->app->make(Debts::class);
        $debts->register('credit_cards', 'credit_cards.view', fn (string $userId): array => $this->app->make(Sources::class)->cards($userId),
            // Their accounts are there all the same.
            ['accounts.view', fn (string $userId): array => $this->app->make(Sources::class)->cardsWithoutTerms($userId)]);
        $debts->register('scheduled', 'scheduled.view', fn (string $userId): array => $this->app->make(Sources::class)->scheduled($userId));
        $debts->register('contacts', 'dues.view', fn (): array => $this->app->make(Sources::class)->dues());
    }
}
