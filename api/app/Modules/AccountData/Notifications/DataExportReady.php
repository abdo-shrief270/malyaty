<?php

namespace App\Modules\AccountData\Notifications;

use App\Modules\Auth\Notifications\ActionEmail;

/** Says that the copy is ready. It links to the settings page and never to the file, which needs a sign-in. */
final class DataExportReady extends ActionEmail
{
    protected function texts(): string
    {
        return 'account_data::mail.export';
    }

    /**
     * @return array<string, string>
     */
    protected function replacements(): array
    {
        return ['days' => (string) config('account_data.export_days')];
    }
}
