<?php

use App\Modules\Categories\Actions\FindOrCreateTags;
use App\Modules\Categories\Actions\SaveTag;
use App\Modules\Categories\Models\Tag;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Testing\Tenants;

beforeEach(function () {
    $this->workspace = Tenants::workspace();
    $this->in = fn (Closure $callback) => Tenants::within($this->workspace, $callback, as: $this->workspace->owner);
    $this->tags = fn (array $names) => ($this->in)(fn () => app(FindOrCreateTags::class)->handle($names));
});

it('finds the tags that look the same and makes the missing ones', function () {
    $trip = ($this->in)(fn () => app(SaveTag::class)->handle(null, 'رحلة'));

    $tags = ($this->tags)(['Summer', '2026', 'رحله', ' summer ', '٢٠٢٦']);

    expect($tags->pluck('name')->all())->toBe(['Summer', '2026', 'رحلة'])
        ->and($tags[Tag::keyOf('رحلة')]->id)->toBe($trip->id)
        ->and($tags[Tag::keyOf('٢٠٢٦')]->name)->toBe('2026')
        ->and($tags)->toHaveCount(3);
    ($this->in)(function () use ($tags) {
        expect(Tag::query()->count())->toBe(3)
            ->and(Tag::query()->pluck('created_by')->unique()->all())->toBe([$this->workspace->owner->id]);
        $log = ActivityLog::query()->where('action', 'tag.created')->orderBy('id')->get();
        expect($log)->toHaveCount(3)->and($log->pluck('subject_id')->all())->toEqualCanonicalizing(array_values($tags->modelKeys()));
    });

    // Again it makes nothing.
    expect(($this->tags)(['2026', 'رحلة', 'SUMMER'])->pluck('id')->all())->toEqualCanonicalizing($tags->pluck('id')->all())
        ->and(($this->tags)([])->all())->toBe([])
        ->and(($this->in)(fn () => ActivityLog::query()->where('action', 'tag.created')->count()))->toBe(3);
});

it('does not take the tags of another workspace', function () {
    $other = Tenants::workspace();
    $theirs = Tenants::within($other, fn () => app(SaveTag::class)->handle(null, 'Travel'), as: $other->owner);
    RestrictedDatabaseRole::assume();

    expect(($this->tags)(['travel'])->sole()->id)->not->toBe($theirs->id);
});

it('makes nothing when one of the names cannot be a tag', function (string $name) {
    expect(fn () => ($this->tags)(['Good', $name]))->toThrow(fn (ApiException $e) => expect($e->status)->toBe(422)->and(array_keys($e->details['fields']))->toBe(['tags']))
        ->and(($this->in)(fn () => Tag::query()->count()))->toBe(0);
})->with([[''], ['ـ'], ["\u{200F}"], [str_repeat('x', 51)], ["a\0b"], ["\xFF"]]);
