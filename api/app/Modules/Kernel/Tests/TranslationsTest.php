<?php

use App\Modules\Kernel\Entitlements\ModuleGate;
use App\Modules\Kernel\Entitlements\Unlimited;
use App\Modules\Kernel\Modules\ModuleLoader;
use App\Modules\Kernel\Modules\ModuleRegistry;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Kernel\Testing\TenantFixtureTable;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * CLAUDE.md rule 9: every key exists in both `ar` and `en`. This covers the Kernel and every module's lang folder.
 */
it('has every translation key in Arabic and in English', function () {
    $folders = [dirname(__DIR__).'/lang'];
    foreach (app(ModuleRegistry::class)->all() as $module) {
        if (is_dir($module->path.'/lang')) {
            $folders[] = $module->path.'/lang';
        }
    }

    foreach ($folders as $folder) {
        $files = array_unique(array_map('basename', [...glob($folder.'/ar/*.php'), ...glob($folder.'/en/*.php')]));
        expect($files)->not->toBeEmpty();

        foreach ($files as $file) {
            expect(is_file("{$folder}/ar/{$file}"))->toBeTrue("{$folder}/ar/{$file} is missing")
                ->and(is_file("{$folder}/en/{$file}"))->toBeTrue("{$folder}/en/{$file} is missing");

            $arabic = array_keys(Arr::dot(require "{$folder}/ar/{$file}"));
            $english = array_keys(Arr::dot(require "{$folder}/en/{$file}"));

            expect(array_diff($english, $arabic))->toBe([], "{$folder}/ar/{$file} misses keys")
                ->and(array_diff($arabic, $english))->toBe([], "{$folder}/en/{$file} misses keys");
        }
    }
});

it('has an Arabic sentence for every validation message of the framework', function () {
    $english = Arr::dot(Arr::except(require base_path('vendor/laravel/framework/src/Illuminate/Translation/lang/en/validation.php'), ['custom', 'attributes']));
    $arabic = Arr::dot(require base_path('lang/ar/validation.php'));

    expect(array_diff(array_keys($english), array_keys($arabic)))->toBe([], 'lang/ar/validation.php misses messages')
        ->and(array_diff(array_keys($arabic), array_keys($english)))->toBe([], 'lang/ar/validation.php has messages the framework does not know');

    // The same placeholders, apart from the name of the field, which the Arabic sentences leave out on purpose.
    foreach ($english as $key => $sentence) {
        preg_match_all('/:[a-z_]+/', $sentence, $inEnglish);
        preg_match_all('/:[a-z_]+/', $arabic[$key], $inArabic);

        expect(array_values(array_unique($inArabic[0])))->toEqualCanonicalizing(
            array_values(array_diff(array_unique($inEnglish[0]), [':attribute'])),
            "The placeholders of [{$key}] differ",
        );
    }
});

it('answers validation errors in the language of the request', function () {
    $registry = ModuleRegistry::discover(__DIR__.'/Fixtures/Modules', 'App\\Modules\\Kernel\\Tests\\Fixtures\\Modules');
    app(ModuleLoader::class)->load($registry->get('kernel_notes'));
    app()->bind(ModuleGate::class, Unlimited::class);
    TenantFixtureTable::create();
    app(WorkspaceContext::class)->bindId(strtolower((string) Str::ulid()));

    $arabic = $this->withHeader('Accept-Language', 'ar')->postJson('/api/v1/kernel-notes', ['title' => 5])->assertValidationFailed(['title']);
    $english = $this->withHeader('Accept-Language', 'en')->postJson('/api/v1/kernel-notes', ['title' => 5])->assertValidationFailed(['title']);

    expect($arabic->json('error.details.fields.title.0'))->toBe('يجب أن يكون هذا الحقل نصاً.')
        ->and($arabic->json('error.message'))->toBe(__('kernel::errors.validation_failed', [], 'ar'))
        ->and($english->json('error.details.fields.title.0'))->toBe('The title field must be a string.');
});
