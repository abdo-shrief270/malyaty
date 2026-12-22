<?php

namespace App\Modules\Kernel\Testing;

use App\Modules\Kernel\Database\TenantTable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A throwaway tenant table for tests of tenancy itself, secured like a real one. Create it inside the test; the
 * test's transaction removes it again.
 */
final class TenantFixtureTable
{
    public static function create(string $table = 'kernel_test_notes'): void
    {
        Schema::create($table, function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('workspace_id')->index();
            $table->string('title');
            $table->string('visibility')->default('workspace');
            $table->ulid('owner_user_id')->nullable();
            $table->ulid('created_by')->nullable();
            $table->bigInteger('price_amount')->nullable();
            $table->char('currency', 3)->nullable();
            $table->timestampsTz();
        });

        TenantTable::secure($table);
        TenantTable::enum($table, 'visibility', ['workspace', 'private']);
    }
}
