<?php

namespace App\Modules\AccountData\Notifications;

use App\Modules\Auth\Notifications\ActionEmail;

/** Says that the account is closed and until when it can come back. Its button opens the help page of the web app. */
final class AccountDeleted extends ActionEmail
{
    public function __construct(string $url, public readonly string $on)
    {
        parent::__construct($url);
    }

    protected function texts(): string
    {
        return 'account_data::mail.deleted';
    }

    /**
     * @return array<string, string>
     */
    protected function replacements(): array
    {
        return ['date' => $this->on];
    }
}
