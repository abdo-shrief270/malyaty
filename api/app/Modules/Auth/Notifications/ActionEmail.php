<?php

namespace App\Modules\Auth\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * An email with a few lines and one button, written in the recipient's language. The texts come from the lang
 * files of the module that sends it, under `<namespace>::mail.<key>.*`.
 *
 * The link carries a token that is as good as a password until it is used, so the queued job is encrypted: the
 * token is never readable in the queue or among the failed jobs (CLAUDE.md rule 12).
 */
abstract class ActionEmail extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    /** A mail server that does not answer for a moment must not cost somebody the link they are waiting for. */
    public int $tries = 5;

    public function __construct(public readonly string $url) {}

    /**
     * Seconds to wait before each next try: 14 minutes in all, well within the life of every link.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 60, 180, 600];
    }

    /** The translation group, e.g. `auth::mail.verify`. It has `subject`, `intro`, `action` and `outro`. */
    abstract protected function texts(): string;

    /**
     * @return array<string, string>
     */
    protected function replacements(): array
    {
        return [];
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $group = $this->texts();
        $replace = ['app' => (string) config('app.name'), ...$this->replacements()];

        return (new MailMessage)
            ->subject((string) __("{$group}.subject", $replace))
            ->view('auth::mail.action', [
                'direction' => app()->getLocale() === 'ar' ? 'rtl' : 'ltr',
                'language' => app()->getLocale(),
                'appName' => $replace['app'],
                'heading' => (string) __("{$group}.subject", $replace),
                'intro' => (string) __("{$group}.intro", $replace),
                'action' => (string) __("{$group}.action", $replace),
                'outro' => (string) __("{$group}.outro", $replace),
                'fallback' => (string) __('auth::mail.fallback', $replace),
                'url' => $this->url,
            ]);
    }
}
