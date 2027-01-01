<?php

namespace App\Modules\Zakat\Actions;

use App\Modules\Categories\Actions\EnsureSystemCategory;
use App\Modules\Categories\Models\Category;
use App\Modules\Categories\Support\CategoryTree;
use App\Modules\Kernel\Activity\ActivityLogger;

/**
 * The category that zakat is paid in. A workspace has a "Zakat" among its first categories, and that one becomes it when it is still there, so
 * that there are not two. Until then it is a category like any other: who does not use the module can delete it.
 */
final class EnsureZakatCategory
{
    public const string KEY = 'zakat_paid';

    /** What the one from the start is called in DefaultCategories. */
    private const string DEFAULT_KEY = 'zakat';

    public function __construct(private readonly CategoryTree $tree, private readonly EnsureSystemCategory $system, private readonly ActivityLogger $activity) {}

    public function handle(): Category
    {
        $find = fn (): ?Category => Category::query()->where('system_key', self::KEY)->first();

        return $find() ?? $this->tree->change(function () use ($find): Category {
            if (($existing = $find()) !== null) {
                return $existing;
            }
            $default = Category::query()->where('default_key', self::DEFAULT_KEY)->whereNull('system_key')->where('is_archived', false)->where('kind', Category::EXPENSE)->first();
            if ($default === null) {
                return $this->system->handle(self::KEY);
            }
            $default->fill(['system_key' => self::KEY]);
            $changes = ActivityLogger::changes($default);
            $default->save();
            $this->activity->record('category.updated', $default, $changes, withoutActor: true);

            return $default;
        });
    }
}
