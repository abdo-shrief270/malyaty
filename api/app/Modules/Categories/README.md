# Categories

Categories, their default sets and tags (WP-103). A core module: always on. The endpoints are in
`/contracts/openapi/categories.yaml`. Categories and tags are shared by the whole workspace; there are no private ones.

What other modules use:

| Need | Use |
|---|---|
| A `category_id` column | A nullable ULID with a foreign key to `categories` that restricts deletes (`->constrained('categories')`, no `onDelete`). The key also makes a concurrent delete wait for your insert |
| A category id from a client | `Category::query()->where('kind', ...)->where('is_archived', false)->find($id)` with the workspace bound; null answers `422`. An entry that keeps its category may keep an archived one |
| "Is it in use?" | `Support\CategoryUsage::register('<module>', fn (string $categoryId): bool => ...)` in the `boot()` of your service provider. A category in use cannot be deleted (`409 category_in_use`) or change its kind. Count every row, private ones too |
| The category for something the app records itself | `Actions\EnsureSystemCategory::handle(SystemCategories::CARD_INTEREST)`: finds it by key, or makes it. Keys: `CARD_INTEREST`, `CARD_LATE_FEE`, `CARD_ANNUAL_FEE`, `CASH_ADVANCE_FEE`, `LOAN_INTEREST`, `RECONCILIATION_EXPENSE`, `RECONCILIATION_INCOME`, `BANK_FEES` (their parent). Never look one up by its name: people rename them |
| A system category of your own | `Support\SystemCategories::define(new SystemCategory(...))` in `boot()`. It is made the first time it is asked for |
| A default category, whatever it is called now | `categories.default_key`, such as `gold` or `fuel` (`Support\DefaultCategories`). People may have deleted it |
| Tags on your model | `Concerns\HasTags` on the model and an alias in `boot()`: `Relation::morphMap(['transaction' => Transaction::class])`. Then `tags`, `with('tags')` and `->taggedWith($tagIds)` work. Deleting the row for good takes its links along (through the model, not through a query) |
| Changing those tags | `Actions\SyncTags::handle($model, $tagIds)`, after your own permission check. Unknown ids answer `422` on `tag_ids` (or the field you name), and the change is logged on your row as `<alias>.tags_changed` |
| Tags in a response | `Http\Resources\TagResource::summary($tag)`: `{ id, name }` |
| The default categories | `Actions\SeedDefaultCategories::handle()`: once per workspace, in its language and for its type. Safe to call again. It runs when a workspace is created; `php artisan categories:seed-defaults` does it for older ones |

Rules the Actions keep: two levels, a child has the kind of its parent, at most 500 categories in a workspace, an
archived parent has no active children, system categories change only their name, looks and budget group. Do not write
to these tables without the Actions.

Who may do what: `categories.view`, `.create`, `.update`, `.delete` and `.manage` cover categories and tags. Without
`manage`, `update` and `delete` reach what the member made; the default and system categories belong to nobody and need
`manage`, as does the order.
