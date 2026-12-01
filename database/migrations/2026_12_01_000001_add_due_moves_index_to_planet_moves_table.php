<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * Run the migrations.
     *
     * PlanetMoveService::processDueMoves() runs on EVERY authenticated request
     * (GlobalGame middleware) and currently full-scans planet_moves:
     * WHERE time_arrive <= now AND canceled = 0 AND processed = 0.
     * The table stays small (one row per relocation) but the query frequency
     * makes the index worth it.
     */
    public function up(): void
    {
        Schema::table('planet_moves', function (Blueprint $table) {
            if (! Schema::hasIndex('planet_moves', 'idx_pm_processed_canceled_arrive')) {
                $table->index(['processed', 'canceled', 'time_arrive'], 'idx_pm_processed_canceled_arrive');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('planet_moves', function (Blueprint $table) {
            if (Schema::hasIndex('planet_moves', 'idx_pm_processed_canceled_arrive')) {
                $table->dropIndex('idx_pm_processed_canceled_arrive');
            }
        });
    }
};
