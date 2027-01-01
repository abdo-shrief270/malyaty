<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Which card it was that somebody saw: it goes up when the card says something else.
        Schema::table('assistant_actions', fn (Blueprint $table) => $table->unsignedInteger('revision')->default(1));
    }

    public function down(): void
    {
        Schema::table('assistant_actions', fn (Blueprint $table) => $table->dropColumn('revision'));
    }
};
