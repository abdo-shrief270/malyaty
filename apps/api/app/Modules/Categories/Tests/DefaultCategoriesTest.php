<?php

use App\Modules\Auth\Models\User;
use App\Modules\Categories\Actions\EnsureSystemCategory;
use App\Modules\Categories\Actions\SeedDefaultCategories;
use App\Modules\Categories\Models\Category;
use App\Modules\Categories\Models\CategorySeed;
use App\Modules\Categories\Support\DefaultCategories;
use App\Modules\Categories\Support\SystemCategories;
use App\Modules\Categories\Support\SystemCategory;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\DB;

const BUILT_IN = [
    'bank_fees', 'card_annual_fee', 'card_interest', 'card_late_fee', 'cash_advance_fee', 'loan_interest', 'reconciliation_expense', 'reconciliation_income',
];

/** A new workspace has Scheduled switched on, which makes these with it. */
const OF_SCHEDULED = ['gameya_paid', 'gameya_received', 'loan_interest_earned', 'loan_paid_back_by_me', 'loan_paid_back_to_me'];

it('gives a new workspace its categories in its language, each complete', function (string $type, string $locale) {
    $user = User::factory()->create();
    $id = $this->actingAs($user, 'sanctum')->postJson('/api/v1/workspaces', ['type' => $type, 'name' => 'Home', 'locale' => $locale])->assertCreated()->json('data.id');

    Tenants::within(Workspace::query()->findOrFail($id), function () use ($type, $locale, $user) {
        $all = Category::query()->get()->whereNotIn('system_key', OF_SCHEDULED);
        $names = require dirname(__DIR__)."/lang/{$locale}/defaults.php";

        expect($all->whereNotNull('system_key')->pluck('system_key')->sort()->values()->all())->toBe(BUILT_IN)
            ->and($all->whereNull('parent_id')->count())->toBeLessThanOrEqual(35);
        foreach ($all as $category) {
            $key = $category->system_key ?? $category->default_key;
            expect($category->name)->toBe($names[$key])
                ->and($category->icon)->toMatch('/^[a-z0-9]+(-[a-z0-9]+)*$/')
                ->and($category->color)->toMatch('/^#[0-9A-F]{6}$/')
                ->and($category->created_by)->toBeNull()
                ->and($category->is_archived)->toBeFalse()
                ->and($category->sort)->toBeGreaterThan(0);
            // Every expense counts as something, except a difference nobody knows the reason of.
            expect($category->budget_group === null)->toBe($category->kind === 'income' || $key === 'reconciliation_expense', $key);
        }
        expect($all->pluck('default_key')->filter()->duplicates())->toBeEmpty();

        $log = ActivityLog::query()->where('action', 'category.defaults_added')->sole();
        expect($log->changes)->toEqual(['count' => $all->count(), 'locale' => $locale])->and($log->user_id)->toBe($user->id);
    });
})->with(['personal', 'business'])->with(['ar', 'en']);

it('uses a name for every key and a key for every name', function () {
    $keys = [];
    foreach ([DefaultCategories::for('personal'), DefaultCategories::for('personal', 'freelancer'), DefaultCategories::for('business')] as $set) {
        foreach ($set as $parents) {
            foreach ($parents as $key => $parent) {
                array_push($keys, $key, ...array_keys($parent['children'] ?? []));
            }
        }
    }

    expect(array_values(array_unique($keys)))->toEqualCanonicalizing(array_keys(require dirname(__DIR__).'/lang/en/defaults.php'));
});

it('undoes the workspace when its categories cannot be made', function () {
    DB::statement("alter table categories add constraint no_food check (default_key <> 'food')");

    $this->actingAs(User::factory()->create(), 'sanctum')->postJson('/api/v1/workspaces', ['type' => 'personal', 'name' => 'Home'])->assertStatus(500);

    expect(Workspace::query()->count())->toBe(0);
});

it('changes nothing when it runs again', function () {
    $workspace = Tenants::workspace();
    Tenants::within($workspace, function () use ($workspace) {
        Category::query()->where('default_key', 'food')->sole()->update(['name' => 'Yummy', 'color' => '#000000']);
        Category::query()->where('default_key', 'official')->sole()->delete();
        $workspace->update(['locale' => 'ar']);
        $before = Category::query()->orderBy('id')->get()->toArray();

        expect(app(SeedDefaultCategories::class)->handle())->toBe(0)
            ->and(Category::query()->orderBy('id')->get()->toArray())->toBe($before)
            ->and(ActivityLog::query()->where('action', 'category.defaults_added')->count())->toBe(1);
    });
});

it('adds only the missing system categories to a workspace with categories of its own', function () {
    $workspace = Tenants::workspace();
    Tenants::within($workspace, function () {
        $fees = Category::query()->where('system_key', 'bank_fees')->sole();
        Category::query()->whereNotNull('parent_id')->delete();
        Category::query()->whereNotIn('id', [$fees->id])->delete();
        Category::query()->create(['kind' => 'expense', 'name' => 'My own']);

        expect(app(SeedDefaultCategories::class)->handle())->toBe(7)
            ->and(Category::query()->whereNotNull('system_key')->pluck('system_key')->sort()->values()->all())->toBe(BUILT_IN)
            ->and(Category::query()->where('system_key', 'loan_interest')->sole()->parent_id)->toBe($fees->id)
            ->and(Category::query()->whereNull('system_key')->pluck('name')->all())->toBe(['My own']);
    });
});

it('gives the workspaces of before this module their categories', function () {
    $old = Tenants::workspace(null, ['type' => 'business']);
    $new = Tenants::workspace();
    Tenants::within($old, function () {
        Category::query()->whereNotNull('parent_id')->delete();
        Category::query()->delete();
        CategorySeed::query()->delete();
    });
    $count = Tenants::within($new, fn () => Category::query()->count());

    $this->artisan('categories:seed-defaults')->assertSuccessful();

    Tenants::within($old, fn () => expect(Category::query()->where('default_key', 'staff')->exists())->toBeTrue());
    expect(Tenants::within($new, fn () => Category::query()->count()))->toBe($count);
});

it('does not bring back the defaults to people who deleted all of them', function () {
    $workspace = Tenants::workspace();
    $system = fn () => Tenants::within($workspace, function () {
        Category::query()->whereNull('system_key')->whereNotNull('parent_id')->delete();
        Category::query()->whereNull('system_key')->delete();

        return Category::query()->pluck('system_key')->sort()->values()->all();
    });
    expect($system())->toEqualCanonicalizing([...BUILT_IN, ...OF_SCHEDULED]);

    $this->artisan('categories:seed-defaults')->assertSuccessful();

    expect(Tenants::within($workspace, fn () => Category::query()->pluck('system_key')->sort()->values()->all()))->toEqualCanonicalizing([...BUILT_IN, ...OF_SCHEDULED]);
});

it('keeps to the categories people made before the first run, also after they delete them', function () {
    $workspace = Tenants::workspace();
    Tenants::within($workspace, function () {
        Category::query()->whereNull('system_key')->whereNotNull('parent_id')->delete();
        Category::query()->whereNull('system_key')->delete();
        CategorySeed::query()->delete();
        $own = Category::query()->create(['kind' => 'expense', 'name' => 'My own']);

        expect(app(SeedDefaultCategories::class)->handle())->toBe(0);
        $own->delete();
        expect(app(SeedDefaultCategories::class)->handle())->toBe(0);
    });
});

it('offers what people in the region pay for', function () {
    $children = fn (string $type, string $parent): array => array_keys(DefaultCategories::for($type)['expense'][$parent]['children'] ?? []);

    expect($children('personal', 'housing'))->toContain('home_help')
        ->and($children('personal', 'health'))->toContain('insurance')
        ->and($children('personal', 'transport'))->toContain('parking_fines')
        ->and($children('personal', 'personal'))->toContain('cigarettes')
        ->and(DefaultCategories::for('business')['expense'])->toHaveKey('business_insurance')
        ->and(__('categories::defaults.taxi', locale: 'ar'))->toBe('تاكسي وتطبيقات نقل الركاب');
});

it('hands other modules a system category by its key, making it when it is missing', function () {
    $workspace = Tenants::workspace(null, ['locale' => 'ar']);
    $category = fn (string $key) => Tenants::within($workspace, fn () => app(EnsureSystemCategory::class)->handle($key));

    $seeded = Tenants::within($workspace, fn () => Category::query()->where('system_key', 'card_interest')->sole());
    expect($category(SystemCategories::CARD_INTEREST)->id)->toBe($seeded->id);

    Tenants::within($workspace, function () {
        Category::query()->whereNotNull('parent_id')->delete();
        Category::query()->delete();
    });
    $made = $category(SystemCategories::CARD_INTEREST);
    expect($made->name)->toBe('فوائد بطاقة الائتمان')->and($made->kind)->toBe('expense')
        ->and(Tenants::within($workspace, fn () => $made->parent->system_key))->toBe('bank_fees')
        ->and($category(SystemCategories::CARD_INTEREST)->id)->toBe($made->id)
        ->and(Tenants::within($workspace, fn () => Category::query()->count()))->toBe(2);
});

it('takes system categories other modules define', function () {
    $workspace = Tenants::workspace();
    $system = app(SystemCategories::class);
    $system->define(new SystemCategory('fake_clearing', 'expense', 'categories::defaults.taxes', 'receipt', '#525E76'));

    $made = Tenants::within($workspace, fn () => app(EnsureSystemCategory::class)->handle('fake_clearing'));
    expect($made->name)->toBe('Taxes')->and($made->system_key)->toBe('fake_clearing');

    expect(fn () => $system->define(new SystemCategory('fake_clearing', 'expense', 'x', 'x', '#525E76')))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $system->define(new SystemCategory('deep', 'expense', 'x', 'x', '#525E76', parent: 'card_interest')))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $system->define(new SystemCategory('mixed', 'income', 'x', 'x', '#525E76', parent: 'bank_fees')))->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(EnsureSystemCategory::class)->handle('nothing'))->toThrow(InvalidArgumentException::class);
});

it('keeps apart the system categories that do not count', function () {
    $workspace = Tenants::workspace();
    $system = app(SystemCategories::class);
    $system->define(new SystemCategory('fake_handed_over', 'expense', 'categories::defaults.taxes', 'receipt', '#525E76', isCounted: false));
    expect($system->notCounted())->toContain('fake_handed_over')->not->toContain('card_interest', 'bank_fees')
        ->and(fn () => $system->define(new SystemCategory('mixed', 'expense', 'x', 'x', '#525E76', parent: 'bank_fees', isCounted: false)))->toThrow(InvalidArgumentException::class);

    $lent = Tenants::within($workspace, fn () => app(EnsureSystemCategory::class)->handle('fake_handed_over'));
    $client = Tenants::as($this, $workspace->owner, $workspace);
    $client->getJson("/api/v1/categories/{$lent->id}")->assertOk()->assertContract()->assertJsonPath('data.is_counted', false);
    $own = $client->postJson('/api/v1/categories', ['name' => 'Pets', 'kind' => 'expense'])->assertCreated()->assertJsonPath('data.is_counted', true)->json('data.id');

    // Nothing goes inside it, new or moved, and it goes inside nothing.
    $client->postJson('/api/v1/categories', ['name' => 'Toys', 'parent_id' => $lent->id])->assertApiError(422, 'validation_failed', ['parent_id'])->assertContract();
    $client->patchJson("/api/v1/categories/{$own}", ['parent_id' => $lent->id])->assertApiError(422, 'validation_failed', ['parent_id']);
    $client->patchJson("/api/v1/categories/{$lent->id}", ['parent_id' => $own])->assertApiError(422, 'system_category_is_fixed');
    $client->patchJson("/api/v1/categories/{$lent->id}", ['name' => 'Handed over'])->assertOk()->assertJsonPath('data.is_counted', false);
});

it('lets a system category change its name and looks, and nothing else', function () {
    $workspace = Tenants::workspace();
    $fee = Tenants::within($workspace, fn () => Category::query()->where('system_key', 'card_late_fee')->sole());
    $url = "/api/v1/categories/{$fee->id}";
    $client = Tenants::as($this, $workspace->owner, $workspace);

    $client->patchJson($url, ['name' => 'Oops', 'icon' => 'x', 'color' => '#111111', 'budget_group' => 'wants', 'kind' => 'expense', 'is_archived' => false])
        ->assertOk()->assertContract()->assertJsonPath('data.name', 'Oops')->assertJsonPath('data.system_key', 'card_late_fee')
        ->assertJsonPath('data.can', ['update' => true, 'archive' => false, 'delete' => false]);

    foreach ([['is_archived' => true], ['kind' => 'income'], ['parent_id' => null]] as $change) {
        $client->patchJson($url, $change)->assertApiError(422, 'system_category_is_fixed')->assertContract();
    }
    $client->deleteJson($url)->assertApiError(422, 'system_category_is_fixed')->assertContract();
    // What a client says about the key is not heard.
    $client->patchJson($url, ['system_key' => null])->assertOk()->assertJsonPath('data.system_key', 'card_late_fee');
    $client->postJson('/api/v1/categories', ['name' => 'X', 'kind' => 'expense', 'system_key' => 'mine', 'default_key' => 'food'])->assertCreated()->assertJsonPath('data.system_key', null);
});

it('puts work first for a freelancer and takes nothing away', function () {
    [$personal, $freelancer] = [DefaultCategories::for('personal'), DefaultCategories::for('personal', 'freelancer')];
    foreach (['expense' => 'freelance_costs', 'income' => 'freelance_income'] as $kind => $first) {
        expect(array_key_first($freelancer[$kind]))->toBe($first)
            ->and(array_keys($freelancer[$kind]))->toEqualCanonicalizing(array_keys($personal[$kind]));
    }

    $workspace = Tenants::workspace(attributes: ['persona' => 'freelancer', 'locale' => 'en']);
    Tenants::within($workspace, function () {
        $costs = Category::query()->orderBy('sort')->where('kind', 'expense')->whereNull('parent_id')->first();
        expect($costs->default_key)->toBe('freelance_costs')
            ->and(Category::query()->where('parent_id', $costs->id)->orderBy('sort')->pluck('name')->all())
            ->toBe(['Tools and software', 'Platform commissions', 'Freelancers and subcontractors', 'Office and internet', 'Ads']);
    });
});
