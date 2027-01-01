<?php

namespace App\Modules\Categories\Support;

use App\Modules\Categories\Models\Category;
use App\Modules\Kernel\Http\Errors\ApiException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * The categories a client chose for a row of another module. Call it inside the transaction that writes the row:
 *
 *     DB::transaction(function () use ($data) {
 *         $category = $this->categories->one($data['category_id'], Category::EXPENSE, 'category_id');
 *         TransactionLine::query()->create(['category_id' => $category->id, ...]);
 *     });
 *
 * Until that transaction ends the category can neither be deleted nor change its kind: both need the row `for update`
 * (`kind` is part of a unique key, so its update takes that lock by itself), which `for key share` keeps waiting. The
 * other way around, this waits for a change that is under way and decides on what it left behind. Changing a name, the
 * order or the archive does not wait, so an entry can still land in a category that is being archived at that moment;
 * it is then like any other entry of an archived category.
 *
 * Ask Actions\EnsureSystemCategory for a system category before this, not after it: it may have to wait for a change
 * that waits for this transaction.
 */
final class EntryCategories
{
    public function __construct(private readonly SystemCategories $system) {}

    /**
     * @param  string  $kind  the kind the entry needs, Category::INCOME or Category::EXPENSE
     * @param  string  $field  where a `422 validation_failed` points
     * @param  string|null  $current  the category the row has already: it may stay although it is archived
     */
    public function one(string $id, string $kind, string $field = 'category_id', ?string $current = null, bool $countedOnly = false): Category
    {
        return $this->many([$field => $id], $kind, $current === null ? [] : [$current], $countedOnly)[$field];
    }

    /**
     * For a row with several lines, in one query. All fields that are wrong are named in one answer.
     *
     * @param  array<string, string>  $ids  category ids by the field they came in, such as `lines.0.category_id`
     * @param  array<string>  $current  the categories the row has already
     * @param  bool  $countedOnly  for a plan or a target: money that only changes hands is no spending, so nothing would ever reach it
     * @return array<string, Category> by the same fields
     */
    public function many(array $ids, string $kind, array $current = [], bool $countedOnly = false): array
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Categories are held for a row only inside the transaction that writes it.');
        }

        $ids = array_map(Str::lower(...), $ids);
        $found = Category::query()->whereKey(array_values(array_unique(array_filter($ids, Str::isUlid(...)))))
            ->lock('for key share')->get()->keyBy('id');

        $categories = $problems = [];
        foreach ($ids as $field => $id) {
            $category = $found->get($id);
            $problem = match (true) {
                // The same for "not there" and "not yours".
                $category === null => 'category_unknown',
                $category->kind !== $kind => 'category_of_other_kind',
                $category->is_archived && ! in_array($id, $current, true) => 'category_is_archived',
                $countedOnly && ! $this->system->counts($category) => 'category_is_not_counted',
                default => null,
            };
            if ($problem !== null) {
                $problems[$field] = [__('categories::errors.'.$problem)];
            } else {
                $categories[$field] = $category;
            }
        }

        return $problems === [] ? $categories : throw ApiException::unprocessable('validation_failed', details: ['fields' => $problems]);
    }
}
