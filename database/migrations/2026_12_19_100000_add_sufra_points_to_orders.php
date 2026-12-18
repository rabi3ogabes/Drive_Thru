<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            // The order's reference at Sufra (shared group points): one per order, for earn, redeem and reverse.
            $table->string('sufra_ref', 60)->nullable()->unique();
            $table->unsignedInteger('sufra_points_redeemed')->default(0);
            $table->unsignedInteger('sufra_points_earned')->default(0);
            $table->string('sufra_error', 120)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropUnique(['sufra_ref']);
            $table->dropColumn(['sufra_ref', 'sufra_points_redeemed', 'sufra_points_earned', 'sufra_error']);
        });
    }
};
