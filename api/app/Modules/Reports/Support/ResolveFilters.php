<?php

namespace App\Modules\Reports\Support;

use App\Modules\Accounts\Models\Account;
use App\Modules\Categories\Models\Category;
use App\Modules\Categories\Models\Tag;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Support\Str;

/**
 * Turns the ids a client filters a report by into ReportFilters. One that is not there answers `422`, and not a report full
 * of zeros that looks like an answer. Archived ones are fine: reports are about the past.
 */
final class ResolveFilters
{
    public function __construct(private readonly WorkspaceContext $context) {}

    /**
     * @param  array{account_id?: string|null, contact_id?: string|null, tag_id?: string|null, category_id?: string|null}  $ids
     * @param  string|null  $type  what the client asked for. A category has a type of its own, which has to be the same
     */
    public function handle(array $ids, ?string $type = null): ReportFilters
    {
        $ids = array_map(Str::lower(...), array_filter($ids, fn (?string $id) => $id !== null));
        $problems = [];
        foreach ([
            // The same answer for "not there", "not in this workspace" and "somebody else's private one".
            'account_id' => fn (string $id) => Account::query()->visibleTo((string) $this->context->userId())->whereKey($id)->exists(),
            'contact_id' => fn (string $id) => Contact::query()->whereKey($id)->exists(),
            'tag_id' => fn (string $id) => Tag::query()->whereKey($id)->exists(),
        ] as $field => $exists) {
            if (isset($ids[$field]) && ! $exists($ids[$field])) {
                $problems[$field] = Str::before($field, '_id').'_unknown';
            }
        }

        $category = isset($ids['category_id']) ? Category::query()->with('children')->find($ids['category_id']) : null;
        if (isset($ids['category_id']) && $category === null) {
            $problems['category_id'] = 'category_unknown';
        } elseif ($category !== null && $type !== null && $category->kind !== $type) {
            $problems['category_id'] = 'category_of_other_type';
        }

        if ($problems !== []) {
            $fields = [];
            foreach ($problems as $field => $message) {
                $fields["filter.{$field}"] = [__('reports::errors.'.$message)];
            }
            throw ApiException::unprocessable('validation_failed', details: ['fields' => $fields]);
        }

        return new ReportFilters(
            type: $type ?? $category?->kind,
            accountId: $ids['account_id'] ?? null,
            contactId: $ids['contact_id'] ?? null,
            tagId: $ids['tag_id'] ?? null,
            categoryIds: $category === null ? null : [$category->id, ...array_values($category->children->map(fn (Category $child): string => $child->id)->all())],
        );
    }
}
