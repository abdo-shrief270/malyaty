<?php

namespace App\Modules\Categories\Actions;

use App\Modules\Categories\Models\Tag;
use App\Modules\Categories\Support\CategoryTree;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The tags of the bound workspace with these names, made where they are missing. For what the app does with names it
 * was given: imports, rules, AI drafts. Attach them with SyncTags:
 *
 *     $tags = $this->findOrCreateTags->handle(['سفر', 'Summer 2026']);
 *     $this->syncTags->handle($transaction, $tags->modelKeys());
 *
 * It checks NO permission. When a member's own request leads here, the caller asks for `categories.create` first.
 *
 * Names are compared as everywhere (Models\Tag::keyOf), so "رحلة" finds "رحله" and keeps its spelling. Two calls at
 * once for the same name get the same tag: the second waits for the first. That is why a job with many rows asks for
 * all their names in one call and not row by row: two jobs that hold some names and wait for others would block.
 */
final class FindOrCreateTags
{
    /** A tag can be renamed or deleted in the moment between looking and holding it. Not many times in a row. */
    private const int ATTEMPTS = 3;

    public function __construct(private readonly WorkspaceContext $context, private readonly ActivityLogger $activity) {}

    /**
     * @param  array<string>  $names  one name twice, in any spelling, is one tag
     * @param  string  $field  where the `422 validation_failed` points for a name that cannot be one (Tag::isName)
     * @return Collection<int|string, Tag> by their key (`$tags[Tag::keyOf($name)]`), in the order they were asked for; held
     *                                     until the caller's transaction ends, so none of them is deleted before then
     */
    public function handle(array $names, string $field = 'tags'): Collection
    {
        $wanted = [];
        foreach ($names as $name) {
            if (! Tag::isName($name)) {
                throw CategoryTree::invalid($field, 'tag_name_invalid', ['max' => Tag::MAX_LENGTH]);
            }
            $wanted[Tag::keyOf($name)] ??= $name;
        }
        if ($wanted === []) {
            return new Collection;
        }

        // A key such as "2026" is a number as an array key.
        $keys = array_map(strval(...), array_keys($wanted));

        return DB::transaction(function () use ($wanted, $keys): Collection {
            for ($attempt = 0; $attempt <= self::ATTEMPTS; $attempt++) {
                $found = Tag::query()->whereIn('name_key', $keys)->lock('for key share')->get()->keyBy('name_key');
                $tags = new Collection;
                $missing = [];
                foreach ($wanted as $key => $name) {
                    $tag = $found->get($key);
                    $tag === null ? $missing[$key] = $name : $tags->put($key, $tag);
                }
                if ($missing === []) {
                    return $tags;
                }

                $this->create($missing);
            }

            throw new RuntimeException('The tags kept changing while they were looked up.');
        });
    }

    /**
     * @param  array<string>  $names  by their key
     */
    private function create(array $names): void
    {
        // In one order, so that two calls with the same names in another order do not wait for each other.
        ksort($names, SORT_STRING);

        $tags = [];
        foreach ($names as $name) {
            $tag = new Tag(['name' => $name, 'created_by' => $this->context->userId()]);
            $tags[] = $tag->forceFill([
                'id' => $tag->newUniqueId(),
                'workspace_id' => $this->context->requireId('Creating tags'),
                'created_at' => $tag->freshTimestampString(),
                'updated_at' => $tag->freshTimestampString(),
            ]);
        }

        // Waits for another request that is making the same tag, and then leaves it to that one.
        $made = Tag::query()->toBase()->insertOrIgnoreReturning(array_map(fn (Tag $tag) => $tag->getAttributes(), $tags), ['id'], ['workspace_id', 'name_key'])->pluck('id')->all();
        foreach ($tags as $tag) {
            if (in_array($tag->id, $made, true)) {
                $this->activity->record('tag.created', $tag, ['name' => $tag->name]);
            }
        }
    }
}
