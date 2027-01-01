<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // For each address, which mail of the invoice was the last one to it: {"pay@nile.example": 2}.
        Schema::table('invoices', fn (Blueprint $table) => $table->jsonb('mailed_to')->nullable());
    }

    public function down(): void
    {
        Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn('mailed_to'));
    }
};
