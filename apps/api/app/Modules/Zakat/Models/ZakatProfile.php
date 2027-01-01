<?php

namespace App\Modules\Zakat\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use App\Modules\Zakat\Models\Concerns\OfOneMember;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * How one member works out their zakat. Read it through `of($user)`, always.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $owner_user_id
 * @property string $nisab_basis
 * @property string $calendar
 * @property string|null $hawl_starts_on Y-m-d
 * @property array<string, array<string, bool>> $rules what counts against the default, by the kind of thing and its id
 * @property Carbon $created_at
 */
class ZakatProfile extends Model
{
    use BelongsToWorkspace, HasUlid, OfOneMember;

    public const string GOLD = 'gold';

    public const string SILVER = 'silver';

    public const string HIJRI = 'hijri';

    public const string GREGORIAN = 'gregorian';

    protected $fillable = ['owner_user_id', 'nisab_basis', 'calendar', 'hawl_starts_on', 'rules'];

    protected $attributes = ['nisab_basis' => self::GOLD, 'calendar' => self::HIJRI, 'rules' => '{}'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['rules' => 'array'];
    }
}
