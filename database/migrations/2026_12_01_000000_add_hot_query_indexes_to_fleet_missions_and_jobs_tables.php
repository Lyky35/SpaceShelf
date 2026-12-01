<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * Run the migrations.
     *
     * Compound indexes for the hottest query shapes found in the 2026-12 performance
     * audit. The two bare foreign-key indexes on fleet_missions are replaced by
     * composites that start with the same columns, so the FK constraints stay
     * satisfied while the hot filters become index-covered.
     *
     * Index strategy:
     *  - from / to composites  : the per-request arrival sweep
     *                            (planet_id_from IN (...) OR planet_id_to IN (...)
     *                            AND processed = 0) currently index-merges two
     *                            single-column FK indexes; the composites push the
     *                            processed filter (and arrival bound on the to-side)
     *                            into the index itself
     *  - destination coords    : bot fleet-save / threat scans, moon-destruction
     *                            fleet redirect and expedition/salvage existence
     *                            checks all filter by galaxy_to + system_to +
     *                            position_to, which no index covered
     *  - user + processed      : the fleet event box (polled on every in-game page),
     *                            fleet-slot counting and the every-5-minutes
     *                            highscore cron all query user_id + processed = 0
     *                            ordered by time_arrival; the existing user_id
     *                            composite requires knowing mission_type first
     *  - processed + canceled  : admin server administration + fleet timing pages
     *                            list all active (or stuck) missions ordered by
     *                            time_arrival without any other leading column
     *  - jobs composite        : matches the database queue driver poll
     *                            (queue = ? AND reserved_at IS NULL AND
     *                            available_at <= ? ORDER BY id) so delayed bot
     *                            jobs stop range-scanning the whole queue
     */
    public function up(): void
    {
        Schema::table('fleet_missions', function (Blueprint $table) {
            // Covers: WHERE planet_id_from IN (...) AND processed = 0
            if (! Schema::hasIndex('fleet_missions', 'idx_fm_from_processed')) {
                $table->index(['planet_id_from', 'processed'], 'idx_fm_from_processed');
            }

            // Covers: WHERE planet_id_to = ? AND processed = 0 AND time_arrival (<=|>) ?
            // (arrival sweep, jump gate check, incoming-hostile scans, alliance depot)
            if (! Schema::hasIndex('fleet_missions', 'idx_fm_to_processed_arrival')) {
                $table->index(['planet_id_to', 'processed', 'time_arrival'], 'idx_fm_to_processed_arrival');
            }

            // Covers: WHERE galaxy_to = ? AND system_to = ? AND position_to = ? (+mission_type/processed filters)
            if (! Schema::hasIndex('fleet_missions', 'idx_fm_dest_coords')) {
                $table->index(['galaxy_to', 'system_to', 'position_to'], 'idx_fm_dest_coords');
            }

            // Covers: WHERE user_id = ? AND processed = 0 ORDER BY time_arrival
            if (! Schema::hasIndex('fleet_missions', 'idx_fm_user_processed_arrival')) {
                $table->index(['user_id', 'processed', 'time_arrival'], 'idx_fm_user_processed_arrival');
            }

            // Covers: WHERE processed = 0 AND canceled = 0 ORDER BY time_arrival (admin listings)
            if (! Schema::hasIndex('fleet_missions', 'idx_fm_processed_canceled_arrival')) {
                $table->index(['processed', 'canceled', 'time_arrival'], 'idx_fm_processed_canceled_arrival');
            }

            // Superseded by the composites above (both start with the same column,
            // which also keeps serving the foreign key constraints).
            if (Schema::hasIndex('fleet_missions', 'fleet_missions_planet_id_from_foreign')) {
                $table->dropIndex('fleet_missions_planet_id_from_foreign');
            }
            if (Schema::hasIndex('fleet_missions', 'fleet_missions_planet_id_to_foreign')) {
                $table->dropIndex('fleet_missions_planet_id_to_foreign');
            }
        });

        Schema::table('jobs', function (Blueprint $table) {
            // Covers the queue poll: WHERE queue = ? AND reserved_at IS NULL
            // AND available_at <= ? ORDER BY id
            if (! Schema::hasIndex('jobs', 'idx_jobs_queue_reserved_available')) {
                $table->index(['queue', 'reserved_at', 'available_at'], 'idx_jobs_queue_reserved_available');
            }

            // Superseded by the composite above.
            if (Schema::hasIndex('jobs', 'jobs_queue_index')) {
                $table->dropIndex('jobs_queue_index');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('jobs', function (Blueprint $table) {
            if (Schema::hasIndex('jobs', 'idx_jobs_queue_reserved_available')) {
                $table->dropIndex('idx_jobs_queue_reserved_available');
            }
            if (! Schema::hasIndex('jobs', 'jobs_queue_index')) {
                $table->index('queue', 'jobs_queue_index');
            }
        });

        Schema::table('fleet_missions', function (Blueprint $table) {
            // Restore the plain foreign-key indexes the create-table migration built
            // FIRST, so the FK constraints are never left without a supporting index.
            if (! Schema::hasIndex('fleet_missions', 'fleet_missions_planet_id_from_foreign')) {
                $table->index('planet_id_from', 'fleet_missions_planet_id_from_foreign');
            }
            if (! Schema::hasIndex('fleet_missions', 'fleet_missions_planet_id_to_foreign')) {
                $table->index('planet_id_to', 'fleet_missions_planet_id_to_foreign');
            }

            foreach ([
                'idx_fm_from_processed',
                'idx_fm_to_processed_arrival',
                'idx_fm_dest_coords',
                'idx_fm_user_processed_arrival',
                'idx_fm_processed_canceled_arrival',
            ] as $index) {
                if (Schema::hasIndex('fleet_missions', $index)) {
                    $table->dropIndex($index);
                }
            }
        });
    }
};
