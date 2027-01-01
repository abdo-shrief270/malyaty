<?php

namespace App\Modules\Reports\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use App\Modules\Reports\Files\Format;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * A report somebody asked for as a file. It is theirs alone, and lasts for a day.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $user_id
 * @property string $report a key of ReportFiles
 * @property array<string, mixed> $params the question
 * @property Format $format
 * @property string $locale
 * @property string $name without the ending
 * @property string $status
 * @property string|null $disk
 * @property string|null $path
 * @property int|null $size bytes
 * @property Carbon|null $expires_at
 * @property Carbon $created_at
 */
class ReportExport extends Model
{
    use BelongsToWorkspace, HasUlid;

    public const string QUEUED = 'queued';

    public const string READY = 'ready';

    public const string FAILED = 'failed';

    protected $table = 'exports';

    protected $fillable = ['user_id', 'report', 'params', 'format', 'locale', 'name', 'status', 'disk', 'path', 'size', 'expires_at'];

    /** Where the file lies is nobody's business, and what was asked for only theirs. */
    protected $hidden = ['disk', 'path', 'params', 'name'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['params' => 'array', 'format' => Format::class, 'size' => 'integer', 'expires_at' => 'datetime'];
    }

    /** What the member is told. A job that died says nothing, so one that takes too long has failed. */
    public function state(): string
    {
        return $this->status === self::QUEUED && $this->created_at->lt(now()->subMinutes((int) config('reports.exports.stuck_minutes'))) ? self::FAILED : $this->status;
    }

    public function fileName(): string
    {
        return "{$this->name}.{$this->format->value}";
    }

    /** @return bool false when the disk keeps it */
    public function deleteFile(): bool
    {
        if ($this->disk === null || $this->path === null) {
            return true;
        }
        $disk = Storage::disk($this->disk);

        return ! $disk->exists($this->path) || $disk->delete($this->path);
    }
}
