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
        // What somebody is told about, as ids and days. Never a name or an amount: the text is made when it is read or sent.
        Schema::create('notifications', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('type', 50);
            $table->string('subject_type', 50);
            $table->ulid('subject_id');
            $table->jsonb('data')->default('{}');
            $table->string('dedupe_key', 150);
            // When push may go out. Null when it went out, or does not.
            $table->timestampTz('deliver_at')->nullable();
            $table->timestampTz('read_at')->nullable();
            $table->timestampTz('created_at');
            $table->unique(['user_id', 'dedupe_key']);
            $table->index(['workspace_id', 'user_id', 'id']);
        });
        DB::statement('create index notifications_unread_index on notifications (workspace_id, user_id) where read_at is null');
        TenantTable::secure('notifications');

        Schema::create('notification_preferences', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            // A group of kinds, or one of the keys with a dot in Models\NotificationPreference.
            $table->string('event_key', 50);
            // Only what the member chose; the rest is the default of the kind.
            $table->jsonb('channels')->default('{}');
            $table->smallInteger('days_before')->nullable();
            // The day of the workspace an email of this kind last went out for.
            $table->date('last_sent_on')->nullable();
            $table->timestampsTz();
            $table->unique(['workspace_id', 'user_id', 'event_key']);
            $table->index('user_id');
        });
        TenantTable::secure('notification_preferences');

        // Of a person, in all their workspaces.
        Schema::create('push_devices', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            // The session or token that asked for push. Push ends with it.
            $table->foreignUlid('user_device_id')->unique()->constrained('user_devices')->cascadeOnDelete();
            $table->string('kind', 5);
            // Encrypted: whoever has them can send to the device.
            $table->text('address');
            $table->text('keys')->nullable();
            $table->char('address_hash', 64)->unique();
            $table->char('language', 2);
            // How long the browser stays signed in without a session. Null when its person did not choose that, and for a phone.
            $table->timestampTz('remembered_until')->nullable();
            $table->timestampTz('last_used_at')->nullable();
            $table->timestampsTz();
            $table->index('user_id');
        });
        TenantTable::enum('push_devices', 'kind', ['web', 'fcm']);
        TenantTable::enum('push_devices', 'language', ['ar', 'en']);
    }

    public function down(): void
    {
        Schema::dropIfExists('push_devices');
        Schema::dropIfExists('notification_preferences');
        Schema::dropIfExists('notifications');
    }
};
