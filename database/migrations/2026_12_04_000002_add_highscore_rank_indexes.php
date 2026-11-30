<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Leaderboard read paths (HighscoreService::getHighscorePlayers /
 * getHighscoreAlliances) filter through the validRanks() scope
 * (general/economy/research/military rank > 0) and paginate
 * ORDER BY {type}_rank for all eight HighscoreType tabs — yet neither
 * highscores nor alliance_highscores indexed a single rank column
 * (alliance_highscores only indexed the four legacy score columns,
 * which no query sorts by). Every leaderboard page was a full-table
 * filesort.
 *
 * Also makes highscores.player_id UNIQUE: GenerateHighscores writes via
 * updateOrCreate(['player_id' => ...]), so one row per player is the
 * intended invariant but was never enforced by the plain FK index.
 * MySQL re-points the FK at the unique index and drops the redundant
 * plain KEY on its own (observed 2026-12-04), hence the guards.
 */
return new class extends Migration
{
    /** @var list<string> */
    private const RANK_COLUMNS = [
        'general_rank',
        'economy_rank',
        'research_rank',
        'military_rank',
        'military_built_rank',
        'military_destroyed_rank',
        'military_lost_rank',
        'honor_rank',
    ];

    public function up(): void
    {
        Schema::table('highscores', function (Blueprint $table): void {
            if (!Schema::hasIndex('highscores', 'highscores_player_id_unique')) {
                $table->unique('player_id');
            }
            foreach (self::RANK_COLUMNS as $column) {
                $index = 'highscores_' . $column . '_index';
                if (!Schema::hasIndex('highscores', $index)) {
                    $table->index($column);
                }
            }
        });

        // The unique index now backs the FK; drop the redundant plain one
        // unless MySQL already reclaimed it.
        if (Schema::hasIndex('highscores', 'highscores_player_id_foreign')) {
            Schema::table('highscores', function (Blueprint $table): void {
                $table->dropIndex('highscores_player_id_foreign');
            });
        }

        Schema::table('alliance_highscores', function (Blueprint $table): void {
            foreach (self::RANK_COLUMNS as $column) {
                $index = 'alliance_highscores_' . $column . '_index';
                if (!Schema::hasIndex('alliance_highscores', $index)) {
                    $table->index($column);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('alliance_highscores', function (Blueprint $table): void {
            foreach (self::RANK_COLUMNS as $column) {
                $index = 'alliance_highscores_' . $column . '_index';
                if (Schema::hasIndex('alliance_highscores', $index)) {
                    $table->dropIndex($index);
                }
            }
        });

        Schema::table('highscores', function (Blueprint $table): void {
            foreach (self::RANK_COLUMNS as $column) {
                $index = 'highscores_' . $column . '_index';
                if (Schema::hasIndex('highscores', $index)) {
                    $table->dropIndex($index);
                }
            }
        });

        if (Schema::hasIndex('highscores', 'highscores_player_id_unique')) {
            Schema::table('highscores', function (Blueprint $table): void {
                if (!Schema::hasIndex('highscores', 'highscores_player_id_foreign')) {
                    $table->index('player_id', 'highscores_player_id_foreign');
                }
                $table->dropUnique('highscores_player_id_unique');
            });
        }
    }
};
