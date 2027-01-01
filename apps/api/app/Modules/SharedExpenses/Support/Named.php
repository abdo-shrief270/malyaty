<?php

namespace App\Modules\SharedExpenses\Support;

use App\Modules\Categories\Models\Category;
use App\Modules\Categories\Support\EntryCategories;
use App\Modules\Categories\Support\SystemCategories;
use App\Modules\Contacts\Support\EntryContacts;

/**
 * What a split names: its contacts and the category of the own part. Held until the database transaction ends, after the
 * account and the expense.
 *
 * @phpstan-import-type PlannedShare from Division
 */
final class Named
{
    public function __construct(
        private readonly EntryContacts $contacts,
        private readonly EntryCategories $categories,
        private readonly SystemCategories $systemCategories,
    ) {}

    /**
     * @param  non-empty-list<PlannedShare>  $plan
     * @param  list<string>  $current  the contacts who have a share already
     */
    public function holdContacts(array $plan, array $current = []): void
    {
        $ids = [];
        foreach ($plan as $index => $share) {
            if ($share['contact_id'] !== null) {
                $ids["shares.{$index}.contact_id"] = $share['contact_id'];
            }
        }
        $this->contacts->many($ids, $current);
    }

    /** @param  string|null  $current  the category a line of the expense has already */
    public function holdCategory(?string $id, ?string $current = null): void
    {
        if ($id !== null && ! $this->systemCategories->counts($this->categories->one($id, Category::EXPENSE, 'category_id', $current))) {
            // The own part is spending. In the category of the others nobody could tell it from their part.
            throw Refused::fields(['category_id' => 'category_does_not_count']);
        }
    }

    public function counts(?string $categoryId): bool
    {
        return $categoryId === null || $this->systemCategories->counts(Category::query()->findOrFail($categoryId));
    }
}
