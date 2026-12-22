<?php

namespace App\Modules\Tenancy\Models;

use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;

/**
 * One permission key of a custom role.
 *
 * @property string $id
 * @property string $role_id
 * @property string $permission
 */
class RolePermission extends Model
{
    use HasUlid;

    protected $fillable = ['permission'];
}
