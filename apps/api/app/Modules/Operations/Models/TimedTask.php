<?php

namespace App\Modules\Operations\Models;

use Cron\CronExpression;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * One entry of the product's timetable (`Schedule`) and how it last went. Written only by Actions\RecordTimedRun.
 *
 * @property string $key
 * @property string $expression
 * @property string $timezone
 * @property Carbon|null $last_run_at
 * @property string|null $last_result
 */
class TimedTask extends Model
{
    public const string OK = 'ok';

    public const string FAILED = 'failed';

    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['last_run_at' => 'datetime'];
    }

    /** The name of a command without its options (`account:purge`), or of a job (`fetch_exchange_rates`). */
    public static function keyOf(Event $task): string
    {
        $key = preg_match('/\bartisan[\'"]? ([\w:-]+)/', (string) $task->command, $command) === 1
            ? $command[1]
            : Str::snake(class_basename((string) ($task->description ?? 'closure')));

        return mb_substr($key, 0, 100);
    }

    /** `five_minutes`, `hour` or `day`, or the cron expression of anything else. */
    public function every(): string
    {
        return match (true) {
            $this->expression === '*/5 * * * *' => 'five_minutes',
            preg_match('/^\d+ \* \* \* \*$/', $this->expression) === 1 => 'hour',
            preg_match('/^\d+ \d+ \* \* \*$/', $this->expression) === 1 => 'day',
            default => $this->expression,
        };
    }

    public function nextRunAt(): Carbon
    {
        return Carbon::instance((new CronExpression($this->expression))->getNextRunDate(now(), timeZone: $this->timezone))->utc();
    }
}
