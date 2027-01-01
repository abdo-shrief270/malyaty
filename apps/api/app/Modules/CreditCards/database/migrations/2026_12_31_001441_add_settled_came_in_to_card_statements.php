<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('card_statements', function (Blueprint $table) {
            // What had come onto the card up to the statement day when the balance was remembered. With less than that a payment was taken back.
            $table->bigInteger('settled_came_in_amount')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('card_statements', function (Blueprint $table) {
            $table->dropColumn('settled_came_in_amount');
        });
    }
};
