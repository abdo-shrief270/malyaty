<?php

use App\Modules\Kernel\Entitlements\ModuleGate;
use App\Modules\Kernel\Modules\ModuleLoader;
use App\Modules\Kernel\Modules\ModuleRegistry;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Kernel\Testing\TenantFixtureTable;
use App\Modules\Kernel\Tests\Fixtures\Modules\Notes\Models\Note;
use App\Modules\Kernel\Tests\Fixtures\Modules\Notes\Policies\NotePolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

beforeEach(function () {
    $registry = ModuleRegistry::discover(__DIR__.'/Fixtures/Modules', 'App\\Modules\\Kernel\\Tests\\Fixtures\\Modules');
    app(ModuleLoader::class)->load($registry->get('kernel_notes'));
    config(['kernel.default_locale' => 'ar']);
});

it('serves a module\'s routes under /api/v1', function () {
    $this->getJson('/api/v1/kernel-errors/hello')->assertOk()->assertExactJson(['message' => 'Hello']);
});

it('loads a module\'s translations under its key and follows Accept-Language', function () {
    // The test client always sends "en-us,en" unless told otherwise; a language the product lacks gets the default.
    $this->getJson('/api/v1/kernel-errors/hello', ['Accept-Language' => 'en'])->assertExactJson(['message' => 'Hello']);
    $this->getJson('/api/v1/kernel-errors/hello', ['Accept-Language' => 'ar-EG,ar;q=0.9,en;q=0.5'])->assertExactJson(['message' => 'مرحباً']);
    $this->getJson('/api/v1/kernel-errors/hello', ['Accept-Language' => 'fr'])->assertExactJson(['message' => 'مرحباً']);
});

it('registers a module\'s migrations folder', function () {
    expect(app('migrator')->paths())->toContain(__DIR__.'/Fixtures/Modules/Notes/database/migrations');
});

it('finds the policy of a module\'s model without registration', function () {
    expect(Gate::getPolicyFor(Note::class))->toBeInstanceOf(NotePolicy::class);
});

it('answers 403 module_disabled on every route of a module the workspace switched off', function () {
    TenantFixtureTable::create();
    app()->instance(ModuleGate::class, new class implements ModuleGate
    {
        public function enabled(string $moduleKey): bool
        {
            return $moduleKey !== 'kernel_notes';
        }

        public function pausedMessage(string $moduleKey): ?string
        {
            return null;
        }
    });
    app(WorkspaceContext::class)->bindId(strtolower((string) Str::ulid()));

    $this->getJson('/api/v1/kernel-notes')
        ->assertApiError(403, 'module_disabled')
        ->assertJsonPath('error.details.module', 'kernel_notes');
});

it('leaves a switched-off module\'s routes without a workspace to the module itself', function () {
    app()->instance(ModuleGate::class, new class implements ModuleGate
    {
        public function enabled(string $moduleKey): bool
        {
            return false;
        }

        public function pausedMessage(string $moduleKey): ?string
        {
            return null;
        }
    });

    $this->getJson('/api/v1/kernel-errors/hello')->assertOk();
});
