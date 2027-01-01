<?php

namespace App\Modules\Feedback\Notifications;

use App\Modules\Auth\Models\User;
use App\Modules\Auth\Notifications\ActionEmail;
use App\Modules\Feedback\Models\FeedbackItem;
use Illuminate\Notifications\Messages\MailMessage;

/** The answer to what somebody wrote. What was typed is text in it, never a link. */
final class FeedbackAnswered extends ActionEmail
{
    public function __construct(string $url, public readonly string $itemId, public readonly string $title, public readonly string $answer)
    {
        parent::__construct($url);
    }

    /** Asked when the mail leaves: not to somebody suspended since or to an address nobody confirmed, about a message they deleted, or with an answer that another one replaced. */
    public function shouldSend(User $notifiable): bool
    {
        return ! $notifiable->trashed() && $notifiable->hasVerifiedEmail() && FeedbackItem::query()->whereKey($this->itemId)->where('answer', $this->answer)->exists();
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = parent::toMail($notifiable);

        return $mail->view('feedback::mail.answered', [...$mail->viewData, 'about' => $this->title, 'answer' => $this->answer]);
    }

    protected function texts(): string
    {
        return 'feedback::mail.answered';
    }
}
