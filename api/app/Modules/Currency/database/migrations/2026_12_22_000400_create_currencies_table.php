<?php

use App\Modules\Currency\Support\CurrencySeed;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Global: the same for every workspace, so no workspace_id and no row-level security.
        Schema::create('currencies', function (Blueprint $table) {
            $table->char('code', 3)->primary();
            $table->string('name', 100);
            $table->string('name_ar', 100);
            $table->string('symbol', 16);
            $table->string('symbol_ar', 16);
            $table->smallInteger('minor_unit');
            $table->timestampsTz();
        });
        DB::statement("alter table currencies add constraint currencies_code_check check (code ~ '^[A-Z]{3}$')");
        DB::statement('alter table currencies add constraint currencies_minor_unit_check check (minor_unit between 0 and 4)');

        CurrencySeed::run();
    }

    public function down(): void
    {
        Schema::dropIfExists('currencies');
    }
};
