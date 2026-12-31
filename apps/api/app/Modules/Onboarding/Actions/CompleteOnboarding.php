<?php

namespace App\Modules\Onboarding\Actions;

use App\Modules\Accounts\Actions\CreateAccount;
use App\Modules\Accounts\Actions\SwitchOnModulesForAccount;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Onboarding\Models\OnboardingResponse;
use App\Modules\Onboarding\Support\Answers;
use App\Modules\Tenancy\Actions\CreateWorkspace;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Support\PermissionResolver;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * The user approved their answers: the workspace, its accounts with what is in them, and the modules they call for. All of
 * it or nothing. The Actions it calls write the activity log.
 */
final class CompleteOnboarding
{
    public function __construct(
        private readonly CreateWorkspace $createWorkspace,
        private readonly CreateAccount $createAccount,
        private readonly SwitchOnModulesForAccount $switchOn,
        private readonly WorkspaceContext $context,
        private readonly PermissionResolver $permissions,
    ) {}

    /**
     * @param  array{purpose: string, name?: string|null, currency: string, accounts: list<array{type: string, name: string, currency: string, balance?: Money}>, was_typed?: bool}  $answers
     * @return array{Workspace, list<string>} with the keys of the modules that were switched on
     */
    public function handle(User $user, array $answers): array
    {
        [$type, $persona] = Answers::PURPOSES[$answers['purpose']];

        [$workspace, $accounts, $response] = DB::transaction(function () use ($user, $answers, $type, $persona): array {
            $workspace = $this->createWorkspace->handle($user, [
                'type' => $type,
                'persona' => $persona,
                'name' => $answers['name'] ?? (string) __('onboarding::names.'.$answers['purpose']),
                'base_currency' => $answers['currency'],
            ]);

            return $this->asOwner($workspace, $user, fn (): array => [
                $workspace,
                array_map(fn (array $account) => $this->createAccount->handle([
                    'type' => $account['type'],
                    'name' => $account['name'],
                    'currency' => $account['currency'],
                    'opening_balance' => $account['balance'] ?? Money::zero($account['currency']),
                ]), $answers['accounts']),
                OnboardingResponse::query()->create([
                    'user_id' => $user->id,
                    'path' => ($answers['was_typed'] ?? false) ? OnboardingResponse::BY_AI : OnboardingResponse::BY_PERSONA,
                    'persona' => $persona,
                    'answers' => [
                        'currency' => $answers['currency'],
                        'accounts' => array_map(fn (array $account) => ['type' => $account['type'], 'currency' => $account['currency']], $answers['accounts']),
                    ],
                    'resulting_modules' => [],
                    'completed_at' => now(),
                ]),
            ]);
        });

        // After the transaction: see SwitchOnModulesForAccount.
        $modules = $this->asOwner($workspace, $user, function () use ($accounts, $response): array {
            $modules = [];
            foreach ($accounts as $account) {
                $modules = [...$modules, ...$this->switchOn->handle($account)];
            }
            $response->update(['resulting_modules' => $modules]);

            return $modules;
        });

        return [$workspace, $modules];
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function asOwner(Workspace $workspace, User $user, Closure $callback): mixed
    {
        return $this->context->runAs($workspace, function () use ($user, $callback): mixed {
            $role = WorkspaceMember::query()->where('user_id', $user->id)->with('role')->firstOrFail()->role;
            $this->context->actingAs($user->id, Role::OWNER, $this->permissions->for($role));

            return $callback();
        });
    }
}
