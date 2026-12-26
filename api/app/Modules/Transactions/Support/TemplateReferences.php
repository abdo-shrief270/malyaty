<?php

namespace App\Modules\Transactions\Support;

use App\Modules\Accounts\Support\EntryAccounts;
use App\Modules\Categories\Models\Category;
use App\Modules\Categories\Models\Tag;
use App\Modules\Categories\Support\EntryCategories;
use App\Modules\Contacts\Support\EntryContacts;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Models\TransactionLine;
use App\Modules\Transactions\Models\TransactionTemplate;
use Illuminate\Support\Arr;

/** What the payload of a template names, checked when it is saved. When it is used, recording checks it once more. */
final class TemplateReferences
{
    public function __construct(
        private readonly EntryAccounts $accounts,
        private readonly EntryContacts $contacts,
        private readonly EntryCategories $categories,
        private readonly Dimensions $dimensions,
    ) {}

    /**
     * The accounts, held until the template is stored: whoever hides one waits and then finds the template.
     *
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $current  the ids the template names already
     */
    public function holdAccounts(array $payload, bool $isShared, array $current): void
    {
        $ids = self::prefixed(Arr::only($payload, TransactionTemplate::ACCOUNT_FIELDS));
        if ($ids === []) {
            return;
        }
        $problems = [];
        foreach ($this->accounts->many($ids, $current) as $field => $account) {
            if ($isShared && $account->isPrivate()) {
                $problems[$field] = 'shared_template_with_private_account';
            }
        }
        if ($problems !== []) {
            throw Refused::fields($problems);
        }
    }

    /**
     * Everything else.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $before  the payload the template has: what it names already may be archived by now
     */
    public function hold(array $payload, array $before): void
    {
        $current = self::idsIn($before);
        if (($contact = self::prefixed(Arr::only($payload, ['contact_id']))) !== []) {
            $this->contacts->many($contact, $current);
        }
        $this->dimensions->hold('branch_id', self::prefixed(Arr::only($payload, ['branch_id'])), $current);

        $named = [];
        foreach (is_array($payload['lines'] ?? null) ? $payload['lines'] : [] as $index => $line) {
            foreach (['category_id', ...TransactionLine::DIMENSIONS] as $column) {
                if (is_string($line[$column] ?? null)) {
                    $named[$column]["payload.lines.{$index}.{$column}"] = $line[$column];
                }
            }
        }
        if (isset($named['category_id'])) {
            $this->categories->many($named['category_id'], $payload['type'] === Transaction::INCOME ? Category::INCOME : Category::EXPENSE, $current);
        }
        foreach (TransactionLine::DIMENSIONS as $column) {
            $this->dimensions->hold($column, $named[$column] ?? [], $current);
        }

        $tagIds = is_array($payload['tag_ids'] ?? null) ? $payload['tag_ids'] : [];
        if ($tagIds !== [] && Tag::query()->whereKey($tagIds)->count() !== count($tagIds)) {
            throw ApiException::unprocessable('validation_failed', details: ['fields' => ['payload.tag_ids' => [__('categories::errors.tags_unknown')]]]);
        }
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, string>
     */
    private static function prefixed(array $fields): array
    {
        $prefixed = [];
        foreach ($fields as $field => $id) {
            if (is_string($id)) {
                $prefixed["payload.{$field}"] = $id;
            }
        }

        return $prefixed;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    private static function idsIn(array $payload): array
    {
        return array_values(array_filter(Arr::flatten($payload), is_string(...)));
    }
}
