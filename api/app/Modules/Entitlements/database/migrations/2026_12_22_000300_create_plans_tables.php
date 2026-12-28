<?php

use App\Modules\Kernel\Database\TenantTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plans', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('key', 64)->unique();
            $table->string('name', 100);
            $table->boolean('is_default')->default(false);
            // Module keys the plan includes; ["*"] is every module.
            $table->jsonb('modules')->default('[]');
            // Limit per metric; a metric that is missing or null has no limit.
            $table->jsonb('limits')->default('{}');
            $table->timestampsTz();
        });
        DB::statement('create unique index plans_default_unique on plans (is_default) where is_default');

        // The one plan at launch (docs/04-modules-and-onboarding.md §7): every module, with limits. The numbers are
        // a starting point; the super-admin changes them without a release.
        DB::table('plans')->insert([
            'id' => Str::lower((string) Str::ulid()),
            'key' => 'free',
            'name' => 'Free',
            'is_default' => true,
            'modules' => json_encode(['*']),
            'limits' => json_encode([
                'ai_credits' => 100,
                'storage_bytes' => 1_073_741_824,
                'webhook_events' => 1_000,
                'api_requests' => 1_000,
                'members' => 10,
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Schema::create('workspace_subscriptions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->foreignUlid('plan_id')->constrained('plans')->restrictOnDelete();
            $table->string('status', 16);
            $table->timestampTz('started_at');
            $table->timestampTz('ends_at')->nullable();
            $table->jsonb('meta')->default('{}');
            $table->timestampsTz();
        });
        TenantTable::enum('workspace_subscriptions', 'status', ['active', 'ended']);
        // One plan at a time.
        DB::statement("create unique index workspace_subscriptions_active_unique on workspace_subscriptions (workspace_id) where status = 'active'");
        TenantTable::secure('workspace_subscriptions');

        Schema::create('usage_counters', function (Blueprint $table) {
            $table->ulid('id')->primary();
            TenantTable::workspaceColumn($table);
            $table->string('metric', 64);
            // 'YYYY-MM' for monthly metrics, 'YYYY-MM-DD' for daily ones, 'total' for a running total.
            $table->string('period', 10);
            $table->bigInteger('value')->default(0);
            $table->timestampsTz();
            $table->unique(['workspace_id', 'metric', 'period']);
        });
        TenantTable::secure('usage_counters');
    }

    public function down(): void
    {
        Schema::dropIfExists('usage_counters');
        Schema::dropIfExists('workspace_subscriptions');
        Schema::dropIfExists('plans');
    }
};
