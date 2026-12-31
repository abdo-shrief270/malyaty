<?php

use App\Modules\Kernel\Modules\Manifest;
use App\Modules\Kernel\Modules\ModuleRegistry;

function manifest(array $data): Manifest
{
    return Manifest::fromArray($data, '/tmp/'.$data['key'], 'App\\Modules\\'.ucfirst($data['key']));
}

it('discovers every module.php under a folder', function () {
    $registry = ModuleRegistry::discover(__DIR__.'/Fixtures/Modules', 'App\\Modules\\Kernel\\Tests\\Fixtures\\Modules');

    expect($registry->has('kernel_notes'))->toBeTrue()
        ->and($registry->get('kernel_notes')->namespace)->toBe('App\\Modules\\Kernel\\Tests\\Fixtures\\Modules\\Notes')
        ->and($registry->get('kernel_notes')->nav[0])->toBe(['key' => 'notes', 'route' => '/app/notes', 'icon' => 'note', 'order' => 10, 'permission' => 'kernel_notes.view'])
        ->and($registry->permissions())->toHaveKey('kernel_notes.view', 'kernel_notes')
        ->and($registry->ownerOnlyPermissions())->toBe(['kernel_notes.manage']);
});

it('has a fingerprint that changes with any manifest', function () {
    $manifest = fn (array $data) => Manifest::fromArray(['key' => 'notes', ...$data], __DIR__, 'App\\Modules\\Notes');
    $registry = new ModuleRegistry([$manifest(['quick_actions' => ['note.create']])]);

    expect($registry->fingerprint())->toBe((new ModuleRegistry([$manifest(['quick_actions' => ['note.create']])]))->fingerprint())
        ->not->toBe((new ModuleRegistry([$manifest(['quick_actions' => ['note.add']])]))->fingerprint())
        ->not->toBe((new ModuleRegistry)->fingerprint());
});

it('loads the real modules of the application without a complaint', function () {
    $registry = app(ModuleRegistry::class);

    foreach ($registry->all() as $module) {
        expect($module->key)->toMatch('/^[a-z][a-z0-9_]*$/');
    }
    expect($registry->has('kernel_notes'))->toBeFalse();
});

it('resolves what a module requires and what depends on it, through other modules too', function () {
    $registry = new ModuleRegistry([
        manifest(['key' => 'scheduled']),
        manifest(['key' => 'forecast', 'requires' => ['scheduled']]),
        manifest(['key' => 'planning', 'requires' => ['forecast']]),
        manifest(['key' => 'goals']),
    ]);

    expect($registry->requirementsOf('planning'))->toBe(['scheduled', 'forecast'])
        ->and($registry->requirementsOf('goals'))->toBe([])
        ->and($registry->dependantsOf('scheduled'))->toBe(['forecast', 'planning'])
        ->and($registry->dependantsOf('planning'))->toBe([]);
});

it('separates platform modules from the features a workspace sees', function () {
    $registry = new ModuleRegistry([
        manifest(['key' => 'tenancy', 'system' => true]),
        manifest(['key' => 'accounts', 'core' => true]),
        manifest(['key' => 'custody', 'workspace_types' => ['business']]),
    ]);

    expect(array_keys($registry->features()))->toBe(['accounts', 'custody'])
        ->and($registry->get('tenancy')->alwaysOn())->toBeTrue()
        ->and($registry->get('accounts')->alwaysOn())->toBeTrue()
        ->and($registry->get('custody')->alwaysOn())->toBeFalse()
        ->and($registry->get('custody')->supports('personal'))->toBeFalse()
        ->and($registry->get('custody')->supports('business'))->toBeTrue();
});

it('refuses a broken manifest', function (array $modules, string $message) {
    expect(fn () => new ModuleRegistry(array_map(manifest(...), $modules)))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'a key that is not snake_case' => [[['key' => 'Credit-Cards']], 'snake_case'],
    'an unknown entry' => [[['key' => 'cards', 'navigation' => []]], 'unknown manifest entries'],
    'a permission that is not module.action' => [[['key' => 'cards', 'permissions' => ['cards.destroy']]], 'not `<module>.<action>`'],
    'a nav entry with an undeclared permission' => [[['key' => 'cards', 'nav' => [['key' => 'c', 'route' => '/c', 'icon' => 'c', 'permission' => 'cards.view']]]], 'does not declare'],
    'an owner-only permission that is not declared' => [[['key' => 'cards', 'owner_only_permissions' => ['cards.manage']]], 'owner-only'],
    'a workspace type that does not exist' => [[['key' => 'cards', 'workspace_types' => ['family']]], 'workspace_types'],
    'a requirement that does not exist' => [[['key' => 'cards', 'requires' => ['scheduled']]], 'does not exist'],
    'two modules with one key' => [[['key' => 'cards'], ['key' => 'cards']], 'Two modules'],
    'one permission in two modules' => [[['key' => 'cards', 'permissions' => ['cards.view']], ['key' => 'other', 'permissions' => ['cards.view']]], 'is declared by'],
    'modules that require each other' => [[['key' => 'a', 'requires' => ['b']], ['key' => 'b', 'requires' => ['a']]], 'in a circle'],
]);

it('knows the same widget sizes as the contract', function () {
    $schema = json_decode((string) file_get_contents(base_path('../../packages/contracts/schemas/capabilities.schema.json')), true);

    expect($schema['properties']['widgets']['items']['properties']['size']['enum'])->toBe(Manifest::WIDGET_SIZES);
    foreach (Manifest::WIDGET_SIZES as $size) {
        expect(manifest(['key' => 'one', 'widgets' => [['key' => 'a', 'size' => $size]]])->widgets[0]['size'])->toBe($size);
    }
    expect(fn () => manifest(['key' => 'one', 'widgets' => [['key' => 'a', 'size' => 'xl']]]))->toThrow(InvalidArgumentException::class, 'sm, md, lg, full');
});
