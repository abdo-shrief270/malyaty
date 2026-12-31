<?php

namespace App\Modules\Categories\Testing;

use App\Modules\Categories\Concerns\HasTags;
use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;

/**
 * A model with tags, for tests: call Kernel\Testing\TenantFixtureTable::create('taggable_test_notes') and give it an
 * alias in the morph map first.
 *
 * @property string $id
 * @property string $title
 */
class TaggableNote extends Model
{
    use BelongsToWorkspace, HasTags, HasUlid;

    protected $table = 'taggable_test_notes';

    protected $guarded = [];
}
