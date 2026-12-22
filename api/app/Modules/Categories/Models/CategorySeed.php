<?php

namespace App\Modules\Categories\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;

/**
 * The mark that a workspace had its chance at the default categories (Actions\SeedDefaultCategories). The categories
 * themselves cannot tell: people may delete every one of them.
 *
 * @property string $id
 * @property string $workspace_id
 */
class CategorySeed extends Model
{
    use BelongsToWorkspace, HasUlid;

    protected $guarded = ['*'];
}
