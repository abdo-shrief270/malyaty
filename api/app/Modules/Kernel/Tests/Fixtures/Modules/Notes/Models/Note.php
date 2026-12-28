<?php

namespace App\Modules\Kernel\Tests\Fixtures\Modules\Notes\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use App\Modules\Kernel\Concerns\HasVisibility;
use App\Modules\Kernel\Money\MoneyCast;
use Illuminate\Database\Eloquent\Model;

class Note extends Model
{
    use BelongsToWorkspace, HasUlid, HasVisibility;

    protected $table = 'kernel_test_notes';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['price' => MoneyCast::class];
    }
}
