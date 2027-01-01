<?php

use App\Modules\Assistant\Actions\ConfirmAction;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Support\PermissionResolver;
use Illuminate\Contracts\Console\Kernel;

// Approves a card in a process of its own, for CardConcurrencyTest, as ConcurrentBilling.php of Invoicing does its work.
if (getenv('CONCURRENT_CONFIRM') !== false && ! function_exists('test')) {
    require __DIR__.'/../../../../vendor/autoload.php';
    $app = require __DIR__.'/../../../../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    [$database, $workspaceId, $userId, $actionId] = json_decode((string) getenv('CONCURRENT_CONFIRM'), true);
    config(['database.connections.pgsql' => $database]);

    $context = app(WorkspaceContext::class);
    echo $context->runAs(Workspace::query()->findOrFail($workspaceId), function () use ($context, $userId, $actionId): string {
        $role = WorkspaceMember::query()->where('user_id', $userId)->with('role.permissions')->firstOrFail()->role;
        $context->actingAs($userId, $role->key, app(PermissionResolver::class)->for($role));
        try {
            return app(ConfirmAction::class)->handle(User::query()->findOrFail($userId), $actionId, 1)->status;
        } catch (ApiException $e) {
            return $e->errorCode;
        }
    });
}
