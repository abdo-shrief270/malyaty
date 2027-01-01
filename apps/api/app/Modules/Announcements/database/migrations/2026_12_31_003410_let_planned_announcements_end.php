<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // One that is planned can be ended before it ever starts. SaveAnnouncement looks at the two when somebody sets them.
        DB::statement('alter table announcements drop constraint announcements_ends_check');
    }

    public function down(): void
    {
        DB::statement('update announcements set starts_at = null where ends_at <= starts_at');
        DB::statement('alter table announcements add constraint announcements_ends_check check (ends_at > starts_at)');
    }
};
