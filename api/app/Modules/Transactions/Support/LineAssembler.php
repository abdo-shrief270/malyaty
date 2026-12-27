<?php

namespace App\Modules\Transactions\Support;

use App\Modules\Categories\Models\Category;
use App\Modules\Categories\Support\EntryCategories;
use App\Modules\Kernel\Money\Money;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Models\TransactionLine;
use Illuminate\Database\Eloquent\Collection;

/**
 * The lines of an income or an expense, from what a request says about them. They add up to the transaction in both
 * currencies when this is done. Nothing is stored here: the new list becomes the `lines` of the transaction.
 */
final class LineAssembler
{
    public function __construct(private readonly EntryCategories $categories, private readonly Dimensions $dimensions) {}

    /**
     * @param  Transaction  $transaction  with its new type, amount and base amount
     * @param  list<array{id?: string, category_id?: string|null, amount?: Money, note?: string|null, project_id?: string|null, department_id?: string|null, cost_center_id?: string|null}>|null  $input
     *                                                                                                                                                                                                    the lines it has from now on, or null when they stay as they are
     */
    public function give(Transaction $transaction, ?array $input): void
    {
        $current = $transaction->exists ? $transaction->lines : new Collection;
        // Before they are changed.
        $before = ['category_id' => self::values($current, 'category_id')];
        foreach (TransactionLine::DIMENSIONS as $column) {
            $before[$column] = self::values($current, $column);
        }

        $lines = $input === null ? $this->follow($transaction, $current) : $this->replace($transaction, $current, $input);

        $this->hold($transaction, $lines, $before, checkAll: $input !== null || $transaction->isDirty('type'));
        self::share($transaction, $lines);
        $transaction->setRelation('lines', new Collection($lines));
    }

    /**
     * Gives the line of one side of a transfer the amount of that side.
     */
    public static function giveWhole(Transaction $transaction): void
    {
        $line = ($transaction->exists ? $transaction->lines->first() : null) ?? new TransactionLine;
        $line->amount = $transaction->amount->amount;
        self::share($transaction, [$line]);
        $transaction->setRelation('lines', new Collection([$line]));
    }

    /** After a new base amount: the lines add up to it again. */
    public static function shareAgain(Transaction $transaction): void
    {
        $lines = array_values($transaction->lines->all());
        if ($lines !== []) {
            self::share($transaction, $lines);
        }
    }

    /**
     * Nothing was said about the lines: a single one has the whole amount, several have to fit it already.
     *
     * @param  Collection<int, TransactionLine>  $current
     * @return non-empty-list<TransactionLine>
     */
    private function follow(Transaction $transaction, Collection $current): array
    {
        $lines = array_values($current->all());
        if (count($lines) <= 1) {
            $line = $lines[0] ?? new TransactionLine;
            $line->amount = $transaction->amount->amount;

            return [$line];
        }
        $this->ensureSum($transaction, $lines);

        return $lines;
    }

    /**
     * @param  Collection<int, TransactionLine>  $current
     * @param  list<array{id?: string, category_id?: string|null, amount?: Money, note?: string|null, project_id?: string|null, department_id?: string|null, cost_center_id?: string|null}>  $input
     * @return non-empty-list<TransactionLine>
     */
    private function replace(Transaction $transaction, Collection $current, array $input): array
    {
        $left = $current->keyBy('id');
        $lines = $problems = [];
        foreach ($input as $index => $data) {
            $line = new TransactionLine;
            if (isset($data['id'])) {
                // Taken out, so one line cannot be named twice.
                $line = $left->pull($data['id']);
                if ($line === null) {
                    $problems["lines.{$index}.id"] = 'line_unknown';

                    continue;
                }
            }
            foreach (['category_id', 'note', ...TransactionLine::DIMENSIONS] as $column) {
                if (array_key_exists($column, $data)) {
                    $line->setAttribute($column, $column === 'note' && $data[$column] !== null ? mb_substr($data[$column], 0, TransactionLine::MAX_NOTE) : $data[$column]);
                }
            }

            $amount = $data['amount'] ?? null;
            if ($amount !== null && $amount->currency !== $transaction->currency) {
                $problems["lines.{$index}.amount"] = 'amount_of_other_currency';
            } elseif ($amount !== null) {
                $line->amount = $amount->amount;
            } elseif (count($input) === 1) {
                $line->amount = $transaction->amount->amount;
            } elseif (! $line->exists) {
                $problems["lines.{$index}.amount"] = 'line_needs_amount';
            }
            $lines[] = $line;
        }
        if ($problems !== [] || $lines === []) {
            throw Refused::fields($problems === [] ? ['lines' => 'lines_do_not_add_up'] : $problems, ['currency' => $transaction->currency]);
        }
        $this->ensureSum($transaction, $lines);

        return $lines;
    }

    /**
     * @param  list<TransactionLine>  $lines
     */
    private function ensureSum(Transaction $transaction, array $lines): void
    {
        // At most 50 of them, each far below the size of an integer.
        if (array_sum(array_map(fn (TransactionLine $line) => $line->amount, $lines)) !== $transaction->amount->amount) {
            throw Refused::field('lines', 'lines_do_not_add_up');
        }
    }

    /**
     * Holds what the lines name, so it is still there when they are stored.
     *
     * @param  list<TransactionLine>  $lines
     * @param  array<string, list<string>>  $before  what the transaction named so far, by column
     */
    private function hold(Transaction $transaction, array $lines, array $before, bool $checkAll): void
    {
        $named = fn (string $column) => array_filter(array_combine(
            array_map(fn (int $index) => "lines.{$index}.{$column}", array_keys($lines)),
            array_map(fn (TransactionLine $line) => $line->getAttribute($column), $lines),
        ), is_string(...));

        if ($checkAll && ($categories = $named('category_id')) !== []) {
            $this->categories->many($categories, $transaction->type === Transaction::INCOME ? Category::INCOME : Category::EXPENSE, $before['category_id']);
        }
        foreach (TransactionLine::DIMENSIONS as $column) {
            $this->dimensions->hold($column, array_filter($named($column), fn (string $id) => ! in_array($id, $before[$column], true)), $before[$column]);
        }
    }

    /**
     * Spreads the base amount over the lines by their amounts, to the last minor unit.
     *
     * @param  non-empty-list<TransactionLine>  $lines
     */
    private static function share(Transaction $transaction, array $lines): void
    {
        $shares = $transaction->inBase()->allocate(...array_map(fn (TransactionLine $line) => $line->amount, $lines));
        foreach ($lines as $position => $line) {
            $line->position = $position;
            $line->base_amount = $shares[$position]->amount;
        }
    }

    /**
     * @param  Collection<int, TransactionLine>  $lines
     * @return list<string>
     */
    private static function values(Collection $lines, string $column): array
    {
        return array_values(array_filter($lines->pluck($column)->all(), is_string(...)));
    }
}
