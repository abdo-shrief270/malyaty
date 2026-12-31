<?php

namespace App\Modules\Ai;

use App\Modules\Admin\Support\PanelSections;
use App\Modules\Ai\Support\AiBudget;
use App\Modules\Ai\Support\AiGateway;
use GuzzleHttp\Client as HttpClient;
use Illuminate\Support\ServiceProvider;

final class AiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config/ai.php', 'ai');

        // Tests put a gateway with another transport in its place: see Testing\FakeClaude.
        $this->app->bind(AiGateway::class, fn (): AiGateway => new AiGateway(
            new HttpClient(['timeout' => (int) config('ai.timeout'), 'connect_timeout' => 5]),
            $this->app->make(AiBudget::class),
        ));
    }

    public function boot(PanelSections $sections): void
    {
        $sections->add('ai', order: 80);
    }
}
