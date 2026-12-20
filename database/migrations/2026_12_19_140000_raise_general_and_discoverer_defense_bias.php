<?php

use Illuminate\Database\Migrations\Migration;
use OGame\Models\Bot;

return new class () extends Migration {
    /**
     * Run the migrations.
     *
     * Raises the stored defense_bias of the remaining two bot profiles to
     * match config/bots.php (general 0.25 -> 0.5, discoverer 0.4 -> 0.8)
     * so bots created before the change get the same score-scaled defense
     * ambition as new ones. The dynamic strength factor (1 + general score
     * / strength_score_scale) keeps scaling on top of both.
     *
     * General bots were created when the profile base was 0.0 (no planetary
     * defense at all) and never picked up the later 0.25 base, so doubling
     * a stored zero would stay zero: those resync straight to the new base
     * instead. Discoverer values were jittered around the old 0.4 base, so
     * they simply double and keep their spread.
     *
     * @return void
     */
    public function up(): void
    {
        foreach (Bot::where('profile', 'general')->get() as $bot) {
            $personality = $bot->personality;
            if (!isset($personality['defense_bias'])) {
                continue;
            }

            $stored = (float) $personality['defense_bias'];
            $personality['defense_bias'] = $stored <= 0.0
                ? 0.5
                : round($stored * 2.0, 3);
            $bot->personality = $personality;
            $bot->save();
        }

        foreach (Bot::where('profile', 'discoverer')->get() as $bot) {
            $personality = $bot->personality;
            if (!isset($personality['defense_bias'])) {
                continue;
            }

            $personality['defense_bias'] = round(((float) $personality['defense_bias']) * 2.0, 3);
            $bot->personality = $personality;
            $bot->save();
        }
    }

    /**
     * Reverse the migrations.
     *
     * Halves both profiles back down. Resynced legacy generals (exactly the
     * new 0.5 base) return to the 0.0 they were created with; a jittered
     * value that happens to land on exactly 0.5 is treated the same way —
     * best-effort rollback, the forward path is what matters.
     *
     * @return void
     */
    public function down(): void
    {
        foreach (Bot::where('profile', 'general')->get() as $bot) {
            $personality = $bot->personality;
            if (!isset($personality['defense_bias'])) {
                continue;
            }

            $stored = (float) $personality['defense_bias'];
            $personality['defense_bias'] = $stored === 0.5
                ? 0.0
                : round($stored / 2.0, 3);
            $bot->personality = $personality;
            $bot->save();
        }

        foreach (Bot::where('profile', 'discoverer')->get() as $bot) {
            $personality = $bot->personality;
            if (!isset($personality['defense_bias'])) {
                continue;
            }

            $personality['defense_bias'] = round(((float) $personality['defense_bias']) / 2.0, 3);
            $bot->personality = $personality;
            $bot->save();
        }
    }
};
