<?php

namespace App\Modules\Operations\Actions;

use Illuminate\Support\Facades\DB;

/** Counts what the mail service took, in days of UTC as the service does, and an email for each address as the service does. */
final class CountSentMail
{
    public function handle(int $recipients): void
    {
        // Its own savepoint: if it fails inside somebody's transaction, theirs goes on.
        DB::transaction(fn (): int => DB::table('mail_days')->upsert(
            [['day' => now('UTC')->toDateString(), 'sent' => $recipients, 'last_at' => now()]],
            ['day'],
            ['sent' => DB::raw('mail_days.sent + excluded.sent'), 'last_at'],
        ));
    }
}
