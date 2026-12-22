<?php

use App\Modules\Categories\Actions\DeleteTag;
use App\Modules\Categories\Actions\SaveTag;
use App\Modules\Categories\Actions\SyncTags;
use App\Modules\Categories\Models\Tag;
use App\Modules\Categories\Models\Taggable;
use App\Modules\Categories\Testing\TaggableNote;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Testing\TenantFixtureTable;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    TenantFixtureTable::create('taggable_test_notes');
    $this->morphMap = Relation::morphMap();
    Relation::morphMap(['taggable_note' => TaggableNote::class]);

    $this->workspace = Tenants::workspace();
    $this->in = fn (Closure $callback) => Tenants::within($this->workspace, $callback, as: $this->workspace->owner);
    [$this->a, $this->b, $this->c] = ($this->in)(fn () => array_map(fn (string $name) => app(SaveTag::class)->handle(null, $name), ['Alpha', 'Beta', 'Gamma']));
    $this->note = ($this->in)(fn () => TaggableNote::query()->create(['title' => 'Lunch']));
    $this->sync = fn (array $ids, ?TaggableNote $note = null) => ($this->in)(fn () => app(SyncTags::class)->handle($note ?? $this->note, $ids));
});

afterEach(fn () => Relation::morphMap($this->morphMap, merge: false));

it('gives a row exactly the tags it is told', function () {
    expect(($this->sync)([$this->b->id, $this->a->id, $this->b->id])->pluck('name')->all())->toBe(['Alpha', 'Beta'])
        ->and($this->note->tags->pluck('name')->all())->toBe(['Alpha', 'Beta']);
    $kept = ($this->in)(fn () => Taggable::query()->where('tag_id', $this->b->id)->sole()->id);

    ($this->sync)([$this->c->id, $this->b->id]);

    ($this->in)(function () use ($kept) {
        expect(TaggableNote::query()->with('tags')->sole()->tags->pluck('name')->all())->toBe(['Beta', 'Gamma'])
            // Links that stay are not written again.
            ->and(Taggable::query()->where('tag_id', $this->b->id)->sole()->id)->toBe($kept)
            // The alias, not the class.
            ->and(Taggable::query()->pluck('taggable_type')->unique()->all())->toBe(['taggable_note']);
    });

    ($this->sync)([$this->c->id, $this->b->id]);
    ($this->sync)([]);
    ($this->in)(function () {
        expect(Taggable::query()->count())->toBe(0);
        // Three changes, and one call that changed nothing.
        $log = ActivityLog::query()->where('action', 'taggable_note.tags_changed')->where('subject_id', $this->note->id)->orderBy('id')->get();
        expect($log)->toHaveCount(3)->and($log[2]->changes['tag_ids']['new'])->toBe([]);
    });
});

it('refuses a tag that is not in the workspace, the same whether it exists elsewhere or not', function () {
    ($this->sync)([$this->a->id]);
    $other = Tenants::workspace();
    $theirs = Tenants::within($other, fn () => app(SaveTag::class)->handle(null, 'Theirs'), as: $other->owner);

    foreach ([$theirs->id, '01jabcdefghjkmnpqrstvwxyz0', "\0", ''] as $id) {
        try {
            ($this->sync)([$this->b->id, $id]);
            $this->fail('A tag of nobody was accepted.');
        } catch (ApiException $e) {
            expect($e->status)->toBe(422)->and($e->errorCode)->toBe('validation_failed')->and($e->details['fields'])->toBe(['tag_ids' => [__('categories::errors.tags_unknown')]]);
        }
    }

    expect(($this->in)(fn () => Taggable::query()->pluck('tag_id')->all()))->toBe([$this->a->id]);
});

it('does not tag a row of another workspace', function () {
    $other = Tenants::workspace();
    $theirs = Tenants::within($other, fn () => TaggableNote::query()->create(['title' => 'Theirs']));

    expect(fn () => ($this->sync)([$this->a->id], $theirs))->toThrow(ModelNotFoundException::class);
});

it('needs an alias for the model', function () {
    Relation::morphMap([], merge: false);

    expect(fn () => ($this->sync)([$this->a->id]))->toThrow(LogicException::class);
});

it('finds the rows that carry one of the tags', function () {
    ($this->sync)([$this->a->id, $this->b->id]);
    $other = ($this->in)(fn () => TaggableNote::query()->create(['title' => 'Dinner']));
    ($this->sync)([$this->c->id], $other);
    $titles = fn (array $ids) => ($this->in)(fn () => TaggableNote::query()->taggedWith($ids)->orderBy('id')->pluck('title')->all());

    expect($titles([$this->a->id, $this->b->id]))->toBe(['Lunch'])
        ->and($titles([$this->a->id, $this->c->id]))->toBe(['Lunch', 'Dinner'])
        ->and($titles([]))->toBe([]);
});

it('takes the links along when the tag or the row is deleted', function () {
    ($this->sync)([$this->a->id, $this->b->id]);

    ($this->in)(function () {
        app(DeleteTag::class)->handle($this->a);
        expect(Taggable::query()->pluck('tag_id')->all())->toBe([$this->b->id])->and(TaggableNote::query()->count())->toBe(1);

        $this->note->delete();
        expect(Taggable::query()->count())->toBe(0)->and(Tag::query()->count())->toBe(2);
    });
});

it('lets a member delete their own tag only while nothing carries it', function () {
    $member = Tenants::member($this->workspace);
    $admin = Tenants::member($this->workspace, Role::ADMIN);
    $as = fn ($user) => Tenants::as($this, $user, $this->workspace);
    $can = fn ($user): array => [
        $as($user)->getJson('/api/v1/tags')->assertOk()->assertContract()->collect('data')->pluck('can.delete', 'id')->all(),
        ...array_map(fn (string $id): bool => $as($user)->getJson("/api/v1/tags/{$id}")->assertOk()->json('data.can.delete'), [$this->used, $this->unused]),
    ];
    foreach (['used', 'unused'] as $name) {
        $this->{$name} = $as($member)->postJson('/api/v1/tags', ['name' => $name])->assertCreated()->assertJsonPath('data.can.delete', true)->json('data.id');
    }
    $second = ($this->in)(fn () => TaggableNote::query()->create(['title' => 'Dinner']));
    ($this->sync)([$this->used]);
    ($this->sync)([$this->used, $this->a->id], $second);

    [$list, $used, $unused] = $can($member);
    expect([$list[$this->used], $list[$this->unused], $list[$this->a->id], $used, $unused])->toBe([false, true, false, false, true]);
    [$list, $used, $unused] = $can($admin);
    expect([$list[$this->used], $list[$this->unused], $list[$this->a->id], $used, $unused])->toBe([true, true, true, true, true]);

    $as($member)->deleteJson("/api/v1/tags/{$this->used}")->assertApiError(403, 'forbidden')->assertContract();
    $as($member)->deleteJson("/api/v1/tags/{$this->unused}")->assertNoContent();
    expect(($this->in)(fn () => Taggable::query()->where('tag_id', $this->used)->count()))->toBe(2);

    $as($admin)->deleteJson("/api/v1/tags/{$this->used}")->assertNoContent()->assertContract();
    ($this->in)(function () {
        $log = ActivityLog::query()->where('action', 'tag.deleted')->orderBy('id')->get();
        expect($log->pluck('changes')->all())->toEqual([['name' => 'unused', 'links_removed' => 0], ['name' => 'used', 'links_removed' => 2]])
            ->and(Taggable::query()->pluck('tag_id')->all())->toBe([$this->a->id]);
    });
});

it('looks again under the lock whether a tag is used', function () {
    $member = Tenants::member($this->workspace);
    $own = Tenants::within($this->workspace, fn () => app(SaveTag::class)->handle(null, 'Own'), as: $member);
    // Used between the check of the request and the Action.
    ($this->sync)([$own->id]);

    expect(fn () => Tenants::within($this->workspace, fn () => app(DeleteTag::class)->handle($own), as: $member))->toThrow(ApiException::class)
        ->and(($this->in)(fn () => Taggable::query()->count()))->toBe(1);
});

it('asks once for all the tags of a list whether they are used', function () {
    $member = Tenants::member($this->workspace);
    foreach (range(1, 5) as $i) {
        Tenants::within($this->workspace, fn () => app(SaveTag::class)->handle(null, "Own {$i}"), as: $member);
    }
    $count = function (int $limit) use ($member): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        Tenants::as($this, $member, $this->workspace)->getJson("/api/v1/tags?limit={$limit}")->assertOk();

        return count(DB::getQueryLog());
    };
    $count(1);

    expect($count(100))->toBe($count(1));
});
