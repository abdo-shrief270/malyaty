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
        Schema::create('holdings', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->string('type', 12);
            $table->string('name', 150);
            $table->char('currency', 3);
            $table->decimal('grams', 14, 4)->nullable();
            $table->smallInteger('karat')->nullable();
            $table->bigInteger('purchase_amount')->nullable();
            $table->date('purchased_on')->nullable();
            // Percent a year.
            $table->decimal('return_rate', 7, 4)->nullable();
            $table->string('payout_frequency', 10)->nullable();
            // Only when somebody typed it.
            $table->bigInteger('payout_amount')->nullable();
            $table->foreignUlid('payout_account_id')->nullable()->index()->constrained('accounts');
            $table->date('matures_on')->nullable();
            $table->foreignUlid('scheduled_item_id')->nullable()->index()->constrained('scheduled_items')->nullOnDelete();
            $table->string('visibility', 10)->default('workspace');
            $table->foreignUlid('owner_user_id')->nullable()->index()->constrained('users');
            $table->boolean('is_zakatable');
            // Archived, and the day it was sold or ended.
            $table->date('ended_on')->nullable();
            $table->foreignUlid('created_by')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->softDeletesTz();
            $table->unique(['id', 'workspace_id']);
        });
        TenantTable::enum('holdings', 'type', ['certificate', 'deposit', 'gold', 'vehicle', 'property', 'equipment', 'other']);
        TenantTable::enum('holdings', 'payout_frequency', ['monthly', 'quarterly', 'yearly', 'at_end']);
        TenantTable::enum('holdings', 'visibility', ['workspace', 'private']);
        DB::statement("alter table holdings add constraint holdings_owner_check check ((visibility = 'private') = (owner_user_id is not null))");
        DB::statement("alter table holdings add constraint holdings_gold_check check ((type = 'gold') = (grams is not null and karat is not null) and (grams is null) = (karat is null))");
        DB::statement('alter table holdings add constraint holdings_amounts_check check (grams > 0 and karat in (18, 21, 22, 24) and purchase_amount > 0 and payout_amount > 0)');
        TenantTable::secure('holdings');

        Schema::create('holding_valuations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->ulid('holding_id');
            $table->date('valued_on');
            // In the currency of the holding.
            $table->bigInteger('amount');
            $table->timestampsTz();
            $table->foreign(['holding_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('holdings')->cascadeOnDelete();
            $table->unique(['holding_id', 'valued_on']);
        });
        DB::statement('alter table holding_valuations add constraint holding_valuations_amount_check check (amount >= 0)');
        TenantTable::secure('holding_valuations');

        Schema::create('metal_prices', function (Blueprint $table) {
            $table->ulid('id')->primary();
            // Null for the rows of the feed, which every workspace shares.
            TenantTable::workspaceColumn($table, nullable: true);
            $table->date('price_on');
            $table->string('metal', 6);
            $table->smallInteger('karat');
            $table->char('currency', 3);
            // In major units, like an exchange rate: cents are too coarse for a gram of silver.
            $table->decimal('price_per_gram', 20, 8);
            $table->string('source', 32);
            $table->timestampsTz();
            $table->foreign('currency')->references('code')->on('currencies');
            $table->unique(['workspace_id', 'price_on', 'metal', 'karat', 'currency'])->nullsNotDistinct();
        });
        TenantTable::enum('metal_prices', 'metal', ['gold', 'silver']);
        DB::statement('alter table metal_prices add constraint metal_prices_price_check check (price_per_gram > 0 and karat in (18, 21, 22, 24))');
        // "The latest price of the feed on or before a day."
        DB::statement('create index metal_prices_feed_lookup_index on metal_prices (metal, price_on desc) where workspace_id is null');
        TenantTable::secure('metal_prices', allowGlobalRows: true);
    }

    public function down(): void
    {
        Schema::dropIfExists('metal_prices');
        Schema::dropIfExists('holding_valuations');
        Schema::dropIfExists('holdings');
    }
};
