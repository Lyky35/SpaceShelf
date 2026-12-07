<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SpaceShelf fork-original (best-effort, NOT documented upstream): the
 * highscore list shows an up/down movement indicator next to every position
 * (the vanilla markup stub in players_points.blade.php always rendered the
 * "stay" icon). To compute it, the rank scheduler (GenerateHighscoreRanks,
 * daily at midnight as part of the daily highscore snapshot) snapshots each
 * rank into a prev_*_rank twin right before overwriting it, and
 * HighscoreService exposes the delta as `movement` (positive = climbed since
 * the previous update).
 *
 * One nullable column per HighscoreType tab, mirroring the *_rank columns.
 * NULL means "no baseline yet" (first run after deploy, or the player was
 * excluded with rank 0 until recently) and renders an empty cell.
 */
return new class () extends Migration {
    /** @var list<string> */
    private const PREV_RANK_COLUMNS = [
        'prev_general_rank',
        'prev_economy_rank',
        'prev_research_rank',
        'prev_military_rank',
        'prev_military_built_rank',
        'prev_military_destroyed_rank',
        'prev_military_lost_rank',
        'prev_honor_rank',
    ];

    public function up(): void
    {
        Schema::table('highscores', function (Blueprint $table): void {
            foreach (self::PREV_RANK_COLUMNS as $column) {
                $table->bigInteger($column)->nullable()->default(null);
            }
        });
    }

    public function down(): void
    {
        Schema::table('highscores', function (Blueprint $table): void {
            foreach (self::PREV_RANK_COLUMNS as $column) {
                $table->dropColumn($column);
            }
        });
    }
};
