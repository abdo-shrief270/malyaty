# Categories

Categories, their default sets and tags (WP-103). A core module: always on. The endpoints are in
`/packages/contracts/openapi/categories.yaml`. Categories and tags are shared by the whole workspace; there are no private ones.

What other modules use:

| Need | Use |
|---|---|
| A `category_id` column | A nullable ULID with a foreign key to `categories` that restricts deletes (`->constrained('categories')`, no `onDelete`) |
| A category id from a client | `Support\EntryCategories`, inside the transaction that writes your row: `one($id, Category::EXPENSE, 'category_id', current: $line->category_id)`, or `many(['lines.0.category_id' => $id, ...], $kind, $currentIds)` for all lines at once. Unknown, of the other kind, or archived answers `422` on the field; an archived category the row has already may stay. It holds the category, so nobody deletes it or changes its kind before you commit. Never look the id up yourself: that races with both |
| "Is it in use?" | `Support\CategoryUsage::register('<module>', fn (string $categoryId): bool => ...)` in the `boot()` of your service provider. A category in use cannot be deleted (`409 category_in_use`) or change its kind. Count every row, private ones too |
| The category for something the app records itself | `Actions\EnsureSystemCategory::handle(SystemCategories::CARD_INTEREST)`: finds it by key, or makes it. Keys: `CARD_INTEREST`, `CARD_LATE_FEE`, `CARD_ANNUAL_FEE`, `CASH_ADVANCE_FEE`, `LOAN_INTEREST`, `RECONCILIATION_EXPENSE`, `RECONCILIATION_INCOME`, `BANK_FEES` (their parent). Never look one up by its name: people rename them |
| A system category of your own | `Support\SystemCategories::define(new SystemCategory(...))` in `boot()`. It is made the first time it is asked for. Everybody reads the list, so one that tells something (a loan, zakat) is made when its module is switched on: see Scheduled and Zakat. With `isCounted: false` what is recorded in it is neither income nor spending (money lent, borrowed or paid back); `notCounted()` answers those keys and `counts($category)` tells of one |
| A default category, whatever it is called now | `categories.default_key`, such as `gold` or `fuel` (`Support\DefaultCategories`). People may have deleted it |
| Tags on your model | `Concerns\HasTags` on the model and an alias in `boot()`: `Relation::morphMap(['transaction' => Transaction::class])`. Then `tags`, `with('tags')` and `->taggedWith($tagIds)` work. Deleting the row for good takes its links along (through the model, not through a query) |
| Changing those tags | `Actions\SyncTags::handle($model, $tagIds)`, after your own permission check. Unknown ids answer `422` on `tag_ids` (or the field you name), and the change is logged on your row as `<alias>.tags_changed` |
| Tags by their names (imports, rules, AI drafts) | `Actions\FindOrCreateTags::handle($names)`: finds them or makes the missing ones, then give the ids to `SyncTags`. Safe when two run at once; ask for all names of a job in one call. It checks no permission: for a member's own request check `categories.create` first |
| Comparing tag names yourself | `Models\Tag::keyOf($name)`. Names that look the same have one key (hamza forms, ى/ي, ة/ه, tashkeel, digits, case) |
| Tags in a response | `Http\Resources\TagResource::summary($tag)`: `{ id, name }` |
| The default categories | `Actions\SeedDefaultCategories::handle()`: once per workspace, in its language, for its type and for who it is for (a freelancer has a set of their own). The table `category_seeds` marks who had them, so people who deleted all of them do not get them back; later calls only add missing system categories. It runs when a workspace is created; `php artisan categories:seed-defaults` does it for the workspaces that never had them |

Rules the Actions keep: two levels, a child has the kind of its parent, at most 500 categories in a workspace, an
archived parent has no active children, system categories change only their name, looks and budget group, nothing goes inside one that does not count. Do not write
to these tables without the Actions.

Who may do what: `categories.view`, `.create`, `.update`, `.delete` and `.manage` cover categories and tags. Without
`manage`, `update` and `delete` reach what the member made; the default and system categories belong to nobody and need
`manage`, as does the order. Deleting a tag that anything carries needs `manage` too: its
maker may delete it only while it is unused.
