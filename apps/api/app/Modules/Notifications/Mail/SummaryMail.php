<?php

namespace App\Modules\Notifications\Mail;

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Support\WebLink;
use App\Modules\Notifications\Support\StopLink;
use App\Modules\Notifications\Support\Summary;
use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/**
 * The emails about what happens in a workspace. Each has a link that stops it, for people and for the button of a mail program
 * (RFC 8058).
 *
 * @phpstan-import-type PeriodMoney from Summary
 * @phpstan-import-type Section from Summary
 */
final class SummaryMail extends Mailable
{
    private readonly string $stopUrl;

    /**
     * @param  string  $kind  one of StopLink::KINDS
     * @param  array{money: PeriodMoney|null, sections: list<Section>}  $summary  in the user's language
     */
    public function __construct(private readonly string $workspaceId, private readonly User $user, private readonly string $kind, private readonly array $summary)
    {
        $this->locale($user->preferredLocale());
        $this->stopUrl = StopLink::to($workspaceId, $user->id, $kind, $user->preferredLocale());
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->say("{$this->kind}.subject"));
    }

    public function headers(): Headers
    {
        return new Headers(text: ['List-Unsubscribe' => "<{$this->stopUrl}>", 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click']);
    }

    public function content(): Content
    {
        $language = $this->user->preferredLocale();

        return new Content(view: 'notifications::mail.summary', with: [
            'language' => $language,
            'direction' => $direction = $language === 'ar' ? 'rtl' : 'ltr',
            // The rows of a morning are sentences in the reader's language, those of the summaries only names. A sentence can begin with
            // a name in the other script, and "auto" would go the way of that.
            'way' => $this->kind === StopLink::DAILY ? $direction : 'auto',
            'appName' => (string) config('app.name'),
            'heading' => $this->say("{$this->kind}.subject"),
            'workspace' => (string) Workspace::query()->whereKey($this->workspaceId)->value('name'),
            'money' => $this->summary['money'],
            'sections' => $this->summary['sections'],
            'in' => $this->say('in'),
            'out' => $this->say('out'),
            'action' => $this->say('open'),
            'url' => WebLink::to($this->kind === StopLink::DAILY ? '/app/notifications' : '/app', $language),
            'why' => $this->say("{$this->kind}.why"),
            'stop' => $this->say('stop'),
            'stopUrl' => $this->stopUrl,
            'settings' => $this->say('settings'),
            'settingsUrl' => WebLink::to('/app/settings/notifications', $language),
        ]);
    }

    private function say(string $key): string
    {
        return (string) __("notifications::mail.{$key}", ['name' => $this->user->name], $this->user->preferredLocale());
    }
}
