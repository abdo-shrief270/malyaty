<?php

use App\Modules\Kernel\Database\TenantTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->ulid('id')->primary();
            // Null for the rows of the feed, which every workspace shares.
            TenantTable::workspaceColumn($table, nullable: true);
            $table->date('rate_on');
            $table->char('base', 3);
            $table->char('quote', 3);
            // One unit of `base` in `quote`.
            $table->decimal('rate', 18, 8);
            $table->string('source', 32);
            $table->timestampsTz();
            $table->foreign('base')->references('code')->on('currencies');
            $table->foreign('quote')->references('code')->on('currencies');
            // Two feed rows for the same day and pair are duplicates too, although their workspace is null.
            $table->unique(['workspace_id', 'rate_on', 'base', 'quote'])->nullsNotDistinct();
        });
        DB::statement('alter table exchange_rates add constraint exchange_rates_rate_check check (rate > 0)');
        DB::statement('alter table exchange_rates add constraint exchange_rates_pair_check check (base <> quote)');

        // A workspace has one rate of its own per day and pair, whichever way round: the two directions could
        // contradict each other otherwise.
        DB::statement('create unique index exchange_rates_override_pair_unique on exchange_rates '
            .'(workspace_id, rate_on, least(base, quote), greatest(base, quote)) where workspace_id is not null');
        // "The latest rate of the feed for this pair, on or before a day."
        DB::statement('create index exchange_rates_feed_lookup_index on exchange_rates (base, quote, rate_on desc) where workspace_id is null');

        TenantTable::secure('exchange_rates', allowGlobalRows: true);
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_rates');
    }
};
