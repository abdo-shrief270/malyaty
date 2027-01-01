<?php

namespace App\Modules\Ai;

use App\Modules\Admin\Support\PanelSections;
use App\Modules\Ai\Support\AiBudget;
use App\Modules\Ai\Support\AiFailed;
use App\Modules\Ai\Support\AiGateway;
use App\Modules\Kernel\Http\Errors\ApiException;
use GuzzleHttp\Client as HttpClient;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Support\ServiceProvider;
use Throwable;

final class AiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config/ai.php', 'ai');

        // That a super-admin or the limit stopped Claude is no fault. Without this every message until then is in the error log.
        $this->app->afterResolving(Handler::class, fn (Handler $handler) => $handler->dontReportWhen(
            fn (Throwable $e): bool => ($e instanceof ApiException && $e->errorCode === 'ai_paused') || ($e instanceof AiFailed && $e->reason === AiFailed::PAUSED),
        ));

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
