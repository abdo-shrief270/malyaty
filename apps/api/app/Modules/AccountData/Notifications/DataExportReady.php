<?php

namespace App\Modules\AccountData\Notifications;

use App\Modules\Auth\Notifications\ActionEmail;
use App\Modules\Kernel\Queue\GoesStale;

/** Says that the copy is ready. It links to the settings page and never to the file, which needs a sign-in. */
final class DataExportReady extends ActionEmail implements GoesStale
{
    /** It counts the days to download it in from today. The settings page shows the copy all the same. */
    public static function freshFor(): int
    {
        return 1440;
    }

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
