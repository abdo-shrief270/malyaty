<?php

namespace App\Modules\Announcements\Models;

use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One person saw one announcement, and maybe closed it.
 *
 * @property string $id
 * @property string $announcement_id
 * @property string $user_id
 * @property Carbon $seen_at
 * @property Carbon|null $closed_at
 */
class AnnouncementPerson extends Model
{
    use HasUlid;

    public $timestamps = false;

    protected $table = 'announcement_people';

    protected $fillable = ['announcement_id', 'user_id', 'seen_at', 'closed_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['seen_at' => 'datetime', 'closed_at' => 'datetime'];
    }
}
