<?php

namespace App\Modules\Operations\Models;

use App\Modules\Currency\Feeds\RateFeedUnavailable;
use App\Modules\Kernel\Queue\GoesStale;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use RedisException;
use Symfony\Component\Mailer\Exception\ExceptionInterface as MailerException;
use Symfony\Component\Mime\Exception\ExceptionInterface as MimeException;

/**
 * A row of the framework's `failed_jobs`. Its payload and the message of its exception hold addresses, names and what people
 * wrote, so nothing of them leaves this class but names of classes and what is worked out from them.
 *
 * @property int $id
 * @property string $uuid
 * @property string $payload
 * @property string $exception
 * @property Carbon $failed_at
 */
class FailedTask extends Model
{
    public const string MAIL = 'mail';

    /** Why it failed, by what was thrown. The first that fits: a timeout is one of too many attempts to the framework. */
    private const array REASONS = [
        TimeoutExceededException::class => 'timeout',
        ProcessTimedOutException::class => 'timeout',
        MaxAttemptsExceededException::class => 'too_many_attempts',
        MailerException::class => self::MAIL,
        MimeException::class => self::MAIL,
        ConnectionException::class => 'network',
        ConnectException::class => 'network',
        RedisException::class => 'network',
        RateFeedUnavailable::class => 'network',
    ];

    public $timestamps = false;

    protected $table = 'failed_jobs';

    protected $guarded = [];

    protected $hidden = ['payload', 'exception'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['failed_at' => 'datetime'];
    }

    /** `build_data_export_job`, or with what it carries: `send_queued_notifications:VerifyEmailNotification`. */
    public function taskKey(): string
    {
        $payload = $this->decoded();
        $job = self::className($payload['data']['commandName'] ?? null);
        $carries = self::className($payload['displayName'] ?? null);

        return Str::snake($job ?? $carries ?? 'unknown').($job === null || $carries === null || $carries === $job ? '' : ':'.$carries);
    }

    /** How often it was tried. The queue counts a try when it takes the job, and keeps the payload from before that. */
    public function attempts(): ?int
    {
        $payload = $this->decoded();

        return is_int($payload['attempts'] ?? null) ? min($payload['attempts'] + 1, (int) ($payload['maxTries'] ?? PHP_INT_MAX)) : null;
    }

    /** False when running it again would do nothing by now, or harm: its class says so (GoesStale). */
    public function canRetry(): bool
    {
        $payload = $this->decoded();
        $queuedAt = is_int($payload['createdAt'] ?? null) ? Carbon::createFromTimestamp($payload['createdAt']) : $this->failed_at;

        // The job, and the notification that it carries.
        return array_all([$payload['data']['commandName'] ?? null, $payload['displayName'] ?? null], fn (mixed $class): bool => ! is_string($class)
            || ! is_a($class, GoesStale::class, true) || $queuedAt->copy()->addMinutes($class::freshFor())->isFuture());
    }

    /** What was thrown first, without its message. */
    public function exceptionName(): ?string
    {
        $thrown = $this->thrown();

        return $thrown === null ? null : class_basename($thrown);
    }

    /** @return 'timeout'|'mail'|'network'|'too_many_attempts'|'other' */
    public function reason(): string
    {
        $thrown = (string) $this->thrown();
        foreach (self::REASONS as $class => $reason) {
            if (is_a($thrown, $class, true)) {
                return $reason;
            }
        }

        // Mail that is wrapped so that its words do not reach the log (Invoicing\Jobs\SendInvoiceMail) names the class.
        return preg_match('/Symfony\\\\Component\\\\(Mailer|Mime)\\\\/', (string) strtok($this->exception, "\n")) === 1 ? self::MAIL : 'other';
    }

    /** An exception is kept as text that begins with its class; of several, with the first cause. */
    private function thrown(): ?string
    {
        return preg_match('/\A[A-Za-z_][\w\\\\]*/', $this->exception, $class) === 1 ? $class[0] : null;
    }

    /** Only what looks like one, with its namespace: a job may call itself anything. */
    private static function className(mixed $name): ?string
    {
        return is_string($name) && preg_match('/\A[A-Za-z_]\w*(\\\\\w+)+\z/', $name) === 1 ? class_basename($name) : null;
    }

    /** @return array<string, mixed> */
    private function decoded(): array
    {
        $payload = json_decode($this->payload, true);

        return is_array($payload) ? $payload : [];
    }
}
