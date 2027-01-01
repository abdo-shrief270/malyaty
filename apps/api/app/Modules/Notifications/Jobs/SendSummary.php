<?php

namespace App\Modules\Notifications\Jobs;

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Concerns\WorkspaceAware;
use App\Modules\Notifications\Mail\SummaryMail;
use App\Modules\Notifications\Support\Days;
use App\Modules\Notifications\Support\MailQuota;
use App\Modules\Notifications\Support\Members;
use App\Modules\Notifications\Support\StopLink;
use App\Modules\Notifications\Support\Summary;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Traits\Localizable;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Exception\RfcComplianceException;

/** One email to one member: what came since the last morning, or their week or month. Made when it is sent, with the rights of then. */
final class SendSummary implements ShouldQueue
{
    use Localizable, Queueable, WorkspaceAware;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 180, 600];

    /**
     * @param  string  $kind  one of StopLink::KINDS
     * @param  string  $day  the day of the workspace it goes out on, Y-m-d
     */
    public function __construct(public readonly string $userId, public readonly string $kind, public readonly string $day)
    {
        $this->captureWorkspace();
    }

    public function handle(Members $members, Summary $summary): void
    {
        $moment = Days::nextMoment();
        if ($moment->isFuture()) {
            // The queue was behind and it is night by now. Tomorrow has a daily email of its own.
            if ($this->kind !== StopLink::DAILY) {
                self::dispatch($this->userId, $this->kind, $this->day)->delay($moment);
            }

            return;
        }

        $members->actAs($this->userId, function (User $user) use ($summary): void {
            $this->withLocale($user->preferredLocale(), function () use ($user, $summary): void {
                $content = match (true) {
                    ! $user->hasVerifiedEmail() => null,
                    $this->kind === StopLink::DAILY => $summary->ofDay($user, $this->day),
                    default => $summary->ofPeriod($user, $this->kind, $this->day),
                };
                // The place is taken by the first try, also for the ones after it.
                if ($content === null || ($this->attempts() <= 1 && ! $this->hasRoom())) {
                    return;
                }
                try {
                    Mail::to($user->email)->send(new SummaryMail($this->workspaceId, $user, $this->kind, $content));
                } catch (TransportExceptionInterface|RfcComplianceException $e) {
                    // Its own words repeat the address, and they end in the log.
                    throw new RuntimeException('A summary could not be mailed ('.$e::class.', code '.$e->getCode().').');
                }
            });
        });
    }

    private function hasRoom(): bool
    {
        if (MailQuota::take()) {
            return true;
        }
        Log::warning('A notification email was left out: the emails of the day are used up (NOTIFICATIONS_DAILY_EMAILS).', ['kind' => $this->kind, 'workspace_id' => $this->workspaceId]);

        return false;
    }
}
