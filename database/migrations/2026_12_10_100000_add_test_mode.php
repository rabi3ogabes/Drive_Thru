<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('restaurants', function (Blueprint $table): void {
            $table->timestamp('test_mode_started_at')->nullable();
            $table->foreignId('test_mode_branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->timestamp('test_mode_last_order_at')->nullable();
        });

        foreach (['customers', 'orders'] as $name) {
            Schema::table($name, function (Blueprint $table) use ($name): void {
                $table->boolean('is_test')->default(false);
                $table->index(['restaurant_id', 'is_test'], "{$name}_test_index");
            });
        }
    }

    public function down(): void
    {
        foreach (['customers', 'orders'] as $name) {
            Schema::table($name, function (Blueprint $table) use ($name): void {
                $table->dropIndex("{$name}_test_index");
                $table->dropColumn('is_test');
            });
        }

        Schema::table('restaurants', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('test_mode_branch_id');
            $table->dropColumn(['test_mode_started_at', 'test_mode_last_order_at']);
        });
    }
};
