<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('due_payments', function (Blueprint $table) {
            // The transaction had no category and got that of such payments with this one, and loses it with it.
            $table->boolean('gave_category')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('due_payments', function (Blueprint $table) {
            $table->dropColumn('gave_category');
        });
    }
};
