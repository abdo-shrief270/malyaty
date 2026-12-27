<?php

namespace App\Modules\Reports\Support;

use App\Modules\Categories\Models\Category;
use App\Modules\Kernel\Money\Money;

/**
 * Income or expenses by category: parents with their children, and one entry for the lines without a category. Everything
 * the filters let in is in exactly one entry.
 *
 * @phpstan-type CategoryData array{id: string, name: string, icon: string|null, color: string|null, is_archived: bool}
 * @phpstan-type Child array{category: CategoryData, amount: Money, share: int}
 * @phpstan-type Entry array{category: CategoryData|null, amount: Money, share: int, own_amount: Money, children: list<Child>}
 */
final class ByCategory
{
    public function __construct(private readonly PostedLines $lines, private readonly Sums $sums) {}

    /**
     * @param  ReportFilters  $filters  with a type
     * @return array{total: Money, categories: list<Entry>}
     */
    public function of(Period $period, ReportFilters $filters): array
    {
        $rows = ManyRows::read(fn () => $this->lines->in($period, $filters)->toBase()
            ->groupBy('transaction_lines.category_id')
            ->select('transaction_lines.category_id')
            ->selectRaw('sum(transaction_lines.base_amount)::text as amount')
            ->get());
        // By the id of the category, '' for none. One row for each category at most, and a workspace has 500 of them.
        $own = [];
        foreach ($rows as $row) {
            $own[(string) $row->category_id] = Sums::read($row->amount);
        }
        $total = Sums::add($own);

        $categories = Category::query()->with('parent')->whereKey(array_filter(array_keys($own)))->get()->keyBy('id');
        $parents = $children = [];
        foreach (array_keys($own) as $id) {
            $category = $categories->get($id);
            $parent = $category?->parent;
            $parents[$parent->id ?? $id] = $parent ?? $category;
            if ($category !== null && $parent !== null) {
                $children[$parent->id][$category->id] = $own[$id];
            }
        }

        $amounts = [];
        foreach (array_keys($parents) as $id) {
            $amounts[$id] = Sums::add([$own[$id] ?? '0', ...array_values($children[$id] ?? [])]);
        }
        $entries = [];
        foreach (self::biggestFirst($amounts) as $id) {
            $entries[] = [
                'category' => $parents[$id] === null ? null : self::category($parents[$id]),
                'amount' => $this->sums->money($amounts[$id]),
                'share' => Sums::share($amounts[$id], $total),
                'own_amount' => $this->sums->money($own[$id] ?? '0'),
                'children' => array_map(fn (string $child): array => [
                    'category' => self::category($categories->findOrFail($child)),
                    'amount' => $this->sums->money($children[$id][$child]),
                    'share' => Sums::share($children[$id][$child], $total),
                ], self::biggestFirst($children[$id] ?? [])),
            ];
        }

        return ['total' => $this->sums->money($total), 'categories' => $entries];
    }

    public function total(Period $period, ReportFilters $filters): Money
    {
        $row = ManyRows::read(fn () => $this->lines->in($period, $filters)->toBase()->selectRaw('sum(transaction_lines.base_amount)::text as amount')->first());

        return $this->sums->money(Sums::read($row?->amount));
    }

    /**
     * @param  array<string, numeric-string>  $amounts
     * @return list<string> the keys, in the same order every time
     */
    private static function biggestFirst(array $amounts): array
    {
        $ids = array_map(strval(...), array_keys($amounts));
        usort($ids, fn (string $one, string $other): int => bccomp($amounts[$other], $amounts[$one]) ?: $one <=> $other);

        return $ids;
    }

    /**
     * @return CategoryData
     */
    private static function category(Category $category): array
    {
        return ['id' => $category->id, 'name' => $category->name, 'icon' => $category->icon, 'color' => $category->color, 'is_archived' => $category->is_archived];
    }
}
