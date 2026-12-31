<?php

namespace App\Modules\Assistant\Support;

use App\Modules\Auth\Models\User;
use App\Modules\Entitlements\Support\WorkspaceEntitlements;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Http\Middleware\ResolveWorkspace;
use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\TransientToken;

/**
 * Asks our own API as the member, without leaving the process: the same routes, middleware, validation, policies and Actions
 * as for a request of theirs. It is the only way from Claude to the data. So a tool can do what the member can, sees what
 * they see (CLAUDE.md rules 1 and 2), and a new rule of a module holds here from the moment it is written.
 */
final class InnerApi
{
    public function __construct(
        private readonly Application $app,
        private readonly Router $router,
        private readonly WorkspaceContext $context,
        private readonly User $user,
        private readonly Workspace $workspace,
    ) {}

    public static function for(User $user, Workspace $workspace): self
    {
        return app()->make(self::class, ['user' => $user, 'workspace' => $workspace]);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     *
     * @throws Refusal
     */
    public function get(string $path, array $query = []): array
    {
        return $this->ask('GET', $path.($query === [] ? '' : '?'.http_build_query($query)));
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed> the whole answer, empty for one without content
     *
     * @throws Refusal
     */
    public function ask(string $method, string $path, array $body = []): array
    {
        $outer = $this->app->bound('request') ? $this->app->make('request') : null;
        $request = Request::create('/api/v1/'.$path, $method, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_ACCEPT_LANGUAGE' => $this->app->getLocale(),
            'REMOTE_ADDR' => $outer?->ip(),
            'HTTP_USER_AGENT' => $outer?->userAgent(),
        ], content: $method === 'GET' ? null : (string) json_encode((object) $body));
        $request->headers->set(ResolveWorkspace::HEADER, $this->workspace->id);

        $locale = $this->app->getLocale();
        $driver = Auth::getDefaultDriver();
        $guard = Auth::guard('sanctum');
        $guard->setUser((clone $this->user)->withAccessToken(new TransientToken));

        try {
            // `runAs` puts back what was bound: the middleware of the inner request unbinds its own at the end.
            $response = $this->context->runAs($this->workspace, function () use ($request) {
                $this->app->instance('request', $request);
                // A route keeps its controller, and with it whom it was made for: a worker runs jobs of many people.
                $this->router->getRoutes()->match($request)->flushController();

                return $this->router->dispatch($request);
            });
        } finally {
            if ($outer !== null) {
                $this->app->instance('request', $outer);
            }
            $guard->setUser($this->user);
            Auth::shouldUse($driver);
            $this->app->setLocale($locale);
            $this->app->make(WorkspaceEntitlements::class)->forget();
        }

        $answer = json_decode((string) $response->getContent(), true);
        $answer = is_array($answer) ? $answer : [];
        if ($response->getStatusCode() >= 400) {
            throw new Refusal($response->getStatusCode(), is_array($answer['error'] ?? null) ? $answer['error'] : ['code' => 'server_error', 'message' => 'Error']);
        }

        return $answer;
    }
}
