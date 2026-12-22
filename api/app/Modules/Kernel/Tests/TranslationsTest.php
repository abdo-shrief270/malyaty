<?php

use App\Modules\Kernel\Modules\ModuleRegistry;
use Illuminate\Support\Arr;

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
