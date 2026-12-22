<?php

namespace App\Modules\Categories\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Normalizer;

/**
 * A free word on an entry. Its name is used once in a workspace, whatever its case.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $name
 * @property string $name_key
 * @property string|null $created_by
 * @property Carbon $created_at
 */
class Tag extends Model
{
    use BelongsToWorkspace, HasUlid;

    protected $fillable = ['name', 'created_by'];

    /** Without spaces and invisible marks around it, and with single spaces inside. */
    public static function clean(string $name): string
    {
        return Str::squish($name);
    }

    /** What two names are compared by. */
    public static function keyOf(string $name): string
    {
        $name = self::clean($name);

        return mb_convert_case(Normalizer::normalize($name) ?: $name, MB_CASE_FOLD_SIMPLE);
    }

    public function setNameAttribute(string $name): void
    {
        $this->attributes['name'] = self::clean($name);
        $this->attributes['name_key'] = self::keyOf($name);
    }
}
