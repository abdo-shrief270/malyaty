<?php

namespace App\Modules\Kernel\Testing;

use Illuminate\Support\Facades\DB;

/**
 * Row-level security never applies to a PostgreSQL superuser, and the dev stack and CI connect as one. Tests that
 * assert the policies call `RestrictedDatabaseRole::assume()` first: for the rest of the test the connection acts
 * as a plain role, as the application does in production. The test's transaction rolls the role back.
 */
final class RestrictedDatabaseRole
{
    public static function assume(): void
    {
        if (! DB::scalar('select rolsuper from pg_roles where rolname = current_user')) {
            return;
        }

        $role = 'rls_probe_'.bin2hex(random_bytes(4));

        DB::statement("create role {$role} nosuperuser");
        DB::statement("grant all on all tables in schema public to {$role}");
        DB::statement("set local role {$role}");
    }
}
