<?php

namespace App\Modules\Categories\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;

/**
 * One tag on one row of another module. `taggable_type` is the row's morph map alias. Written by Actions\SyncTags.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $tag_id
 * @property string $taggable_type
 * @property string $taggable_id
 */
class Taggable extends Model
{
    use BelongsToWorkspace, HasUlid;

    protected $fillable = ['tag_id', 'taggable_type', 'taggable_id'];
}
