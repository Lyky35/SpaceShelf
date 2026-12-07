<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * Which BotAllianceService path founded an alliance (fork-original):
     * 'victimization' marks the defensive pact an attacked bot seeks with
     * weaker, non-raiding peers; NULL is the shared-war-enemy / legacy path.
     * Drives invitation and auto-accept routing so victimization pacts recruit
     * non-raiders instead of running the enemy-of-enemy pipeline.
     */
    public function up(): void
    {
        Schema::table('alliances', function (Blueprint $table): void {
            $table->string('founding_path', 20)->nullable()->after('founder_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('alliances', function (Blueprint $table): void {
            $table->dropColumn('founding_path');
        });
    }
};
