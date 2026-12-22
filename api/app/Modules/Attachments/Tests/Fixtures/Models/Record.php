<?php

namespace App\Modules\Attachments\Tests\Fixtures\Models;

use App\Modules\Attachments\Concerns\HasAttachments;
use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use App\Modules\Kernel\Concerns\HasVisibility;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Stands in for a transaction, a holding or a due, none of which exists yet. */
class Record extends Model
{
    use BelongsToWorkspace, HasAttachments, HasUlid, HasVisibility, SoftDeletes;

    protected $table = 'attachments_test_records';

    protected $guarded = [];
}
